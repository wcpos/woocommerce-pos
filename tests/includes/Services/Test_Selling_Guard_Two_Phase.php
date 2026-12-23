<?php
/**
 * Selling_Guard two-phase money pins (#2986).
 *
 * @package WCPOS\WooCommercePOS\Tests\Services
 */

namespace WCPOS\WooCommercePOS\Tests\Services;

// phpcs:disable Squiz.Commenting, Generic.Commenting -- Compact pin scenarios.

use WCPOS\WooCommercePOS\Services\Selling\Line_Port;
use WCPOS\WooCommercePOS\Services\Selling\Tax_State;
use WCPOS\WooCommercePOS\Services\Selling_Guard;
use WCPOS\WooCommercePOS\Sync\Api;
use WCPOS\WooCommercePOS\Sync\Meta_Normalizer;
use WCPOS\WooCommercePOS\Sync\Order_Serializer;
use WCPOS\WooCommercePOS\Tests\Sync\Sync_REST_Store_Test_Case;
use WP_REST_Request;

/**
 * Selling_Guard's two-phase money judgement (#2986): Phase 1 judges tax and builds one Tax_State; Phase 2 judges the
 * money against the stored line or the app's own line maths (Line_Port).
 *
 * Store: the base country taxed at 20%, DE at 19%, FR at 7%, IT at 0%; sales are taxed at the billing address.
 */
class Test_Selling_Guard_Two_Phase extends Sync_REST_Store_Test_Case {
	private const VECTORS = __DIR__ . '/../../fixtures/selling-guard/compute-line-item-vectors.json';
	private const MONEY = array( Selling_Guard::DISCOUNTS, Selling_Guard::PRICES, Selling_Guard::TAXES );

	private $seq = 0;
	private $rec = '';
	private $base;
	private $decimal_qty;

	public function setUp(): void {
		parent::setUp();
		$_SERVER['HTTP_X_WCPOS'] = '1';
		$this->base              = WC()->countries->get_base_country();
		$this->assertNotContains( $this->base, array( 'DE', 'FR', 'IT' ), 'precondition: the base country has its own rate' );
	}

	public function tearDown(): void {
		unset( $_SERVER['HTTP_X_WCPOS'] );
		if ( $this->decimal_qty ) {
			remove_filter( 'wcpos_general_settings', $this->decimal_qty );
			remove_filter( 'woocommerce_stock_amount', 'floatval' );
			add_filter( 'woocommerce_stock_amount', 'intval' );
		}
		parent::tearDown();
	}

	// ---- Fixture. ----

	private function rates(): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_tax_based_on', 'billing' );
		foreach ( array(
			$this->base => '20.0000',
			'DE'        => '19.0000',
			'FR'        => '7.0000',
			'IT'        => '0.0000',
		) as $country => $rate ) {
			\WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country'  => $country,
					'tax_rate'          => $rate,
					'tax_rate_name'     => 'VAT ' . $country,
					'tax_rate_priority' => 1,
					'tax_rate_compound' => 0,
					'tax_rate_shipping' => 1,
					'tax_rate_order'    => 1,
					'tax_rate_class'    => '',
				)
			);
		}
	}

	private function config( bool $incl, int $dp = 2 ): void {
		update_option( 'woocommerce_prices_include_tax', $incl ? 'yes' : 'no' );
		update_option( 'woocommerce_price_num_decimals', $dp );
	}

	/** The current user holds every selling permission except $denied. */
	private function deny( array $denied ): void {
		foreach ( array( Selling_Guard::DISCOUNTS, Selling_Guard::PRICES, Selling_Guard::TAXES, Selling_Guard::CUSTOM_LINES ) as $cap ) {
			wp_get_current_user()->add_cap( $cap, ! in_array( $cap, $denied, true ) );
		}
	}

	private function product( string $price ): \WC_Product {
		return \Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper::create_simple_product(
			array(
				'regular_price' => $price,
				'price'         => $price,
			)
		);
	}

	/** The app's computeLineItem net for $price × $qty at $country (Line_Port, pinned by the vectors test). */
	private function net( string $country, $price, $qty, bool $exempt = false ): string {
		$location = array(
			'country'  => $country,
			'state'    => '',
			'postcode' => '',
			'city'     => '',
		);

		return Line_Port::money( new Tax_State( $location, 'billing', $exempt, wc_prices_include_tax(), wc_get_price_decimals() ), $price, $qty, '', 'taxable' );
	}

	/** $net per unit × $qty as the app's precision writes it. */
	private function scaled( string $net, $from, $to ): string {
		return wc_format_decimal( (float) $net / $from * $to, max( wc_get_price_decimals() + 2, 6 ) );
	}

	/**
	 * The #4127 app's bytes for a quantity edit of the stored line to $q: the port at $country when the stored net is the
	 * port's at the stored quantity, else the stored per-unit net × $q, each rounded at the app's precision.
	 */
	private function honest( int $order_id, string $country, string $price, $q ): string {
		$item   = $this->item( $order_id );
		$stored = $item->get_subtotal();
		$q_s    = $item->get_quantity();
		if ( $this->decimal( $stored ) === $this->decimal( $this->net( $country, $price, $q_s ) ) ) {
			return $this->net( $country, $price, $q );
		}
		$rp = max( wc_get_price_decimals() + 2, 6 );

		return number_format( Line_Port::round_half_up( Line_Port::round_half_up( (float) $stored / $q_s, $rp ) * $q, $rp ), $rp, '.', '' );
	}

	/** Decimal quantities on until tearDown. */
	private function decimal_qty(): void {
		$this->decimal_qty = static function ( $settings ) {
			$settings['decimal_qty'] = true;
			return $settings;
		};
		add_filter( 'wcpos_general_settings', $this->decimal_qty );
		remove_filter( 'woocommerce_stock_amount', 'intval' );
		add_filter( 'woocommerce_stock_amount', 'floatval' );
	}

	/**
	 * An open POS sale born through WooCommerce with the app's birth net: one line of a new product at $price × $qty,
	 * billed and shipped to $country, taxed at $basis. Returns the order id, item id, product and net.
	 */
	private function born( string $country, string $price, $qty, array $meta = array(), string $basis = 'billing' ): array {
		$product = $this->product( $price );
		$order   = wc_create_order();
		$order->set_billing_country( $country );
		$order->set_shipping_country( $country );
		$order->set_created_via( 'woocommerce-pos' );
		$order->update_meta_data( '_woocommerce_pos_tax_based_on', $basis );
		foreach ( $meta as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}
		$exempt = isset( $meta['is_vat_exempt'] ) && 'yes' === $meta['is_vat_exempt'];
		$net    = $this->net( 'base' === $basis ? $this->base : $country, $price, $qty, $exempt );
		$item = new \WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_quantity( $qty );
		$item->set_subtotal( $net );
		$item->set_total( $net );
		$item->add_meta_data( '_woocommerce_pos_data', $this->pos( $price, $price ) );
		$order->add_item( $item );
		$order->calculate_totals();
		$order->set_status( 'pos-open' );
		$this->rec = wp_generate_uuid4();
		$order->update_meta_data( '_woocommerce_pos_uuid', $this->rec );
		$order->save();

		return array( $order->get_id(), $item->get_id(), $product, $net );
	}

	private function pos( $price, $regular ): string {
		return (string) wp_json_encode(
			array(
				'price'         => $price,
				'regular_price' => $regular,
				'tax_status'    => 'taxable',
			)
		);
	}

	/** A line as the app pushes it; a new line when $item_id is 0. pos_data price defaults to the product's. */
	private function line( int $item_id, \WC_Product $product, $qty, $money, $price = null ): array {
		$line = array(
			'product_id' => $product->get_id(),
			'quantity'   => $qty,
			'subtotal'   => $money,
			'total'      => $money,
			'meta_data'  => array(
				array(
					'key'   => '_woocommerce_pos_data',
					'value' => $this->pos( $price ?? $product->get_price(), $product->get_regular_price() ),
				),
			),
		);

		return $item_id ? array( 'id' => $item_id ) + $line : $line;
	}

	private function envelope( string $operation, array $payload, $base_revision = null ) {
		$request = $this->wp_rest_post_request( '/' . Api::ROUTE_NAMESPACE . '/push/orders' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'X-WCPOS-Protocol', '3' );
		$request->set_body(
			(string) wp_json_encode(
				array(
					'mutationId'   => sprintf( 'c9d0e1f2-8888-4999-aaaa-%012d', ++$this->seq ),
					'operation'    => $operation,
					'collection'   => 'orders',
					'recordId'     => $this->rec,
					'baseRevision' => $base_revision,
					'payload'      => $payload,
				)
			)
		);

		return $this->server->dispatch( $request );
	}

	private function revision( int $order_id ): string {
		$request = new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order_id );
		$request->set_param( 'dp', '6' );
		$data = Meta_Normalizer::normalize( rest_do_request( $request )->get_data() );

		return Order_Serializer::canonical_revision( Order_Serializer::add_pos_links( $data, wc_get_order( $order_id ) ) );
	}

	private function entries( array $meta ): array {
		$entries = array(
			array(
				'key'   => '_woocommerce_pos_uuid',
				'value' => $this->rec,
			),
		);
		foreach ( $meta as $key => $value ) {
			$entries[] = array(
				'key'   => $key,
				'value' => $value,
			);
		}

		return $entries;
	}

	/** Push $lines onto the stored sale with the order fields in $order and the order meta in $meta. */
	private function push( int $order_id, array $lines, array $order = array(), array $meta = array() ) {
		$payload = array(
			'line_items' => $lines,
			'meta_data'  => $this->entries( $meta ),
		);

		return $this->envelope( 'update', $payload + $order, $this->revision( $order_id ) );
	}

	/** Create a sale billed to $country with $lines. */
	private function create( string $country, array $lines, array $meta = array() ) {
		$this->rec = wp_generate_uuid4();
		$payload = array(
			'billing'    => array( 'country' => $country ),
			'line_items' => $lines,
			'meta_data'  => $this->entries( array( '_woocommerce_pos_tax_based_on' => 'billing' ) + $meta ),
		);

		return $this->envelope( 'create', $payload );
	}

	private function items( int $order_id ): array {
		return array_values( wc_get_order( $order_id )->get_items() );
	}

	private function item( int $order_id ): \WC_Order_Item_Product {
		$items = $this->items( $order_id );
		$this->assertCount( 1, $items );

		return $items[0];
	}

	private function decimal( $value ): string {
		return wc_format_decimal( $value, false, true );
	}

	private function refused( $response ): array {
		return array_column( (array) ( $response->get_data()['refused'] ?? array() ), 'permission' );
	}

	private function order_id( $response ): int {
		return (int) $response->get_data()['document']['id'];
	}

	/** The push was saved with no refusal and the line holds $money. */
	private function assert_saved( $response, int $order_id, string $money, string $label ): void {
		$this->assertContains( $response->get_status(), array( 200, 201 ), $label . ' ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array(), $this->refused( $response ), $label );
		$item = $this->item( $order_id );
		$this->assertSame( $this->decimal( $money ), $this->decimal( $item->get_subtotal() ), 'subtotal ' . $label );
		$this->assertSame( $this->decimal( $money ), $this->decimal( $item->get_total() ), 'total ' . $label );
	}

	/** The push is a 422 with $code. */
	private function assert_422( $response, string $code, string $label ): void {
		$data = $response->get_data();
		$this->assertSame( 422, $response->get_status(), $label . ' ' . wp_json_encode( $data ) );
		$this->assertSame( $code, $data['code'] ?? null, $label . ' ' . wp_json_encode( $data ) );
	}

	private function gross( \WC_Order_Item_Product $item ): string {
		return wc_format_decimal( (float) $item->get_total() + (float) $item->get_total_tax(), wc_get_price_decimals() );
	}

	// ---- Acceptance 6: the port matches the app. ----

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

	// ---- Acceptance 1: the honest corpus is never refused. ----

	/** A retax: the app keeps the stored net and pushes the new address or tax state. */
	private function retax( string $from, string $price, int $q, array $order, array $meta = array(), array $born_meta = array(), string $basis = 'billing' ): array {
		list( $order_id, $item_id, $product, $net ) = $this->born( $from, $price, $q, $born_meta, $basis );

		return array( $this->push( $order_id, array( $this->line( $item_id, $product, $q, $net ) ), $order, $meta ), $order_id, $net );
	}

	/** Each honest row for quantity $q: name => [row returning [response, order id, money stored], needs TAXES]. */
	private function honest_rows( int $q ): array {
		$rows  = array(
			'bill 19 to 7'        => fn() => $this->retax( 'DE', '9.99', $q, array( 'billing' => array( 'country' => 'FR' ) ) ),
			'bill 7 to 19'        => fn() => $this->retax( 'FR', '9.99', $q, array( 'billing' => array( 'country' => 'DE' ) ) ),
			'bill 19 to 0'        => fn() => $this->retax( 'DE', '9.99', $q, array( 'billing' => array( 'country' => 'IT' ) ) ),
			'ship 19 to 7'        => fn() => $this->retax( 'DE', '9.99', $q, array( 'shipping' => array( 'country' => 'FR' ) ), array(), array(), 'shipping' ),
			'city/zip'            => fn() => $this->retax(
				'DE',
				'9.99',
				$q,
				array(
					'billing' => array(
						'country'  => 'DE',
						'city'     => 'Rx City',
						'postcode' => '10115',
					),
				)
			),
			'FR1 1.00 19 to base' => fn() => $this->retax( 'DE', '1.00', $q, array( 'billing' => array( 'country' => $this->base ) ) ),
			'FR2 1.00 base to 19' => fn() => $this->retax( $this->base, '1.00', $q, array( 'billing' => array( 'country' => 'DE' ) ) ),
			'FR3 2.00 19 to base' => fn() => $this->retax( 'DE', '2.00', $q, array( 'billing' => array( 'country' => $this->base ) ) ),
			'qty no move'         => function () use ( $q ) {
				list( $order_id, $item_id, $product ) = $this->born( 'DE', '9.99', $q );
				$money                                = $this->net( 'DE', '9.99', $q + 2 );
				return array( $this->push( $order_id, array( $this->line( $item_id, $product, $q + 2, $money ) ) ), $order_id, $money );
			},
			'float price'         => function () use ( $q ) {
				list( $order_id, $item_id, $product ) = $this->born( 'DE', '9.99', $q );
				$money                                = $this->net( 'DE', '9.99', $q + 1 );
				return array( $this->push( $order_id, array( $this->line( $item_id, $product, $q + 1, $money, 9.99 ) ) ), $order_id, $money );
			},
			'new line'            => function () use ( $q ) {
				$product  = $this->product( '9.99' );
				$money    = $this->net( 'DE', '9.99', $q );
				$response = $this->create( 'DE', array( $this->line( 0, $product, $q, $money ) ) );
				return array( $response, $this->order_id( $response ), $money );
			},
			'W1 after move'       => function () use ( $q ) {
				list( $order_id, $item_id, $product, $net ) = $this->born( 'DE', '9.99', $q );
				$moved                                      = $this->push( $order_id, array( $this->line( $item_id, $product, $q, $net ) ), array( 'billing' => array( 'country' => 'FR' ) ) );
				$this->assertSame( array(), $this->refused( $moved ) );
				$money = $this->scaled( $net, $q, $q + 1 );
				return array( $this->push( $order_id, array( $this->line( $item_id, $product, $q + 1, $money ) ) ), $order_id, $money );
			},
		);
		$taxes = array(
			'basis by TAXES'      => fn() => $this->retax( 'DE', '9.99', $q, array(), array( '_woocommerce_pos_tax_based_on' => 'base' ) ),
			'exempt on TAXES'     => fn() => $this->retax( 'DE', '9.99', $q, array(), array( 'is_vat_exempt' => 'yes' ) ),
			'exempt off TAXES'    => fn() => $this->retax( 'DE', '9.99', $q, array(), array( 'is_vat_exempt' => 'no' ), array( 'is_vat_exempt' => 'yes' ) ),
		);
		$tag   = static function ( array $rows, bool $taxes ): array {
			return array_map(
				static function ( $row ) use ( $taxes ) {
					return array( $row, $taxes );
				},
				$rows
			);
		};

		return $tag( $rows, false ) + $tag( $taxes, true );
	}

	public function test_honest_corpus_without_money_or_tax_permission_is_never_refused(): void {
		$this->rates();
		$checked = 0;
		foreach ( array( true, false ) as $incl ) {
			foreach ( array( 2, 0 ) as $dp ) {
				$this->config( $incl, $dp );
				foreach ( array( 1, 3, 7 ) as $q ) {
					foreach ( $this->honest_rows( $q ) as $name => list( $row, $taxes ) ) {
						// Arrange: a cashier with no money permission; TAXES only on the rows that change tax.
						$this->deny( $taxes ? array( Selling_Guard::DISCOUNTS, Selling_Guard::PRICES ) : self::MONEY );

						// Act.
						list( $response, $order_id, $money ) = $row();

						// Assert.
						$this->assert_saved( $response, $order_id, $money, sprintf( '%s incl=%d dp=%d q=%d', $name, $incl, $dp, $q ) );
						++$checked;
					}
				}
			}
		}
		$this->assertSame( 12 * 15, $checked );
	}

	/** A no-move qty edit at the app's own value is the unmoved candidate, port( P, q ), exactly. */
	public function test_qty_edit_without_a_move_at_dp_2_and_3_at_the_apps_value_is_accepted(): void {
		$this->rates();
		$this->deny( self::MONEY );
		foreach ( array( true, false ) as $incl ) {
			foreach ( array( 2, 3 ) as $dp ) {
				$this->config( $incl, $dp );
				foreach ( array( array( 1, 7 ), array( 7, 3 ) ) as list( $from, $to ) ) {
					foreach ( array( 'DE', 'FR' ) as $country ) {
						foreach ( array( '9.99', '13.90', '0.99', '1234.56' ) as $price ) {
							// Arrange.
							list( $order_id, $item_id, $product ) = $this->born( $country, $price, $from );
							$money                                = $this->net( $country, $price, $to );

							// Act.
							$response = $this->push( $order_id, array( $this->line( $item_id, $product, $to, $money ) ) );

							// Assert.
							$this->assert_saved( $response, $order_id, $money, sprintf( '%s %s q %d to %d incl=%d dp=%d', $country, $price, $from, $to, $incl, $dp ) );
						}
					}
				}
			}
		}
	}

	public function test_decimal_quantity_at_the_apps_value_is_not_refused(): void {
		// Arrange: decimal quantities on.
		$enable = static function ( $settings ) {
			$settings['decimal_qty'] = true;
			return $settings;
		};
		add_filter( 'wcpos_general_settings', $enable );
		remove_filter( 'woocommerce_stock_amount', 'intval' );
		add_filter( 'woocommerce_stock_amount', 'floatval' );
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product ) = $this->born( 'DE', '9.99', 1 );
		$money                                = $this->net( 'DE', '9.99', 0.5 );

		// Act.
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, 0.5, $money ) ) );

		// Assert.
		$quantity = $this->decimal( $this->item( $order_id )->get_quantity() );
		remove_filter( 'wcpos_general_settings', $enable );
		remove_filter( 'woocommerce_stock_amount', 'floatval' );
		add_filter( 'woocommerce_stock_amount', 'intval' );
		$this->assert_saved( $response, $order_id, $money, 'qty 0.5' );
		$this->assertSame( '0.5', $quantity );
	}

	// ---- Acceptance 2: every leak in VERDICT-b4e742b4 is refused and put back. ----

	/** A tax-inclusive sale of an 11.00 item born at the base rate (20%): net 9.166667, gross 11.00. */
	private function eleven(): array {
		$this->rates();
		$this->config( true );
		$sale = $this->born( $this->base, '11', 1 );
		$this->assertSame( '9.166667', $sale[3], 'precondition: the birth net' );
		$this->assertSame( '11.00', $this->gross( $this->item( $sale[0] ) ), 'precondition: the birth gross' );

		return $sale;
	}

	public function test_e1_refused_exemption_with_a_billing_move_keeps_the_net(): void {
		// Arrange.
		list( $order_id, $item_id, $product, $net ) = $this->eleven();
		$this->deny( self::MONEY );

		// Act.
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, 1, $net ) ), array( 'billing' => array( 'country' => 'FR' ) ), array( 'is_vat_exempt' => 'yes' ) );

		// Assert: the exemption is put back; the net is never cut (the move is an honest retax).
		$this->assertSame( array( Selling_Guard::TAXES ), $this->refused( $response ) );
		$this->assertNotSame( 'yes', wc_get_order( $order_id )->get_meta( 'is_vat_exempt' ) );
		$this->assertSame( '9.166667', $this->decimal( $this->item( $order_id )->get_subtotal() ) );
	}

	public function test_e1_refused_exemption_does_not_price_a_new_line(): void {
		// Arrange.
		list( $order_id, $item_id, $product, $net ) = $this->eleven();
		$this->deny( self::MONEY );
		$extra = $this->product( '11' );

		// Act: a new line at the exempt money (no tax in it: 11).
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, 1, $net ), $this->line( 0, $extra, 1, '11' ) ), array(), array( 'is_vat_exempt' => 'yes' ) );

		// Assert: priced at the sale's effective (not exempt) state.
		$this->assertSame( array( Selling_Guard::PRICES, Selling_Guard::TAXES ), $this->refused( $response ) );
		$items = $this->items( $order_id );
		$this->assertCount( 2, $items );
		$this->assertSame( array( '9.166667', '9.166667' ), array_map( fn( $item ) => $this->decimal( $item->get_subtotal() ), $items ) );
	}

	/**
	 * @dataProvider provide_e2_exemption_values
	 */
	public function test_e2_taxes_holder_exemption_woocommerce_does_not_apply_does_not_price_a_new_line( string $value ): void {
		// Arrange: TAXES held; WooCommerce exempts only on 'yes'.
		list( $order_id, $item_id, $product, $net ) = $this->eleven();
		$this->deny( array( Selling_Guard::DISCOUNTS, Selling_Guard::PRICES ) );
		$extra = $this->product( '11' );

		// Act.
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, 1, $net ), $this->line( 0, $extra, 1, '11' ) ), array(), array( 'is_vat_exempt' => $value ) );

		// Assert.
		$this->assertSame( array( Selling_Guard::PRICES ), $this->refused( $response ) );
		$this->assertSame( array( '9.166667', '9.166667' ), array_map( fn( $item ) => $this->decimal( $item->get_subtotal() ), $this->items( $order_id ) ) );
	}

	public function provide_e2_exemption_values(): array {
		return array(
			'1'    => array( '1' ),
			'true' => array( 'true' ),
			'on'   => array( 'on' ),
		);
	}

	public function test_e2_taxes_holder_exemption_with_a_cut_is_refused(): void {
		// Arrange.
		list( $order_id, $item_id, $product ) = $this->eleven();
		$this->deny( array( Selling_Guard::DISCOUNTS, Selling_Guard::PRICES ) );

		// Act: the net cut to the plain money at the new rate.
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, 1, '9.090909' ) ), array( 'billing' => array( 'country' => 'FR' ) ), array( 'is_vat_exempt' => '1' ) );

		// Assert.
		$this->assertSame( array( Selling_Guard::DISCOUNTS ), $this->refused( $response ) );
		$this->assertSame( '9.166667', $this->decimal( $this->item( $order_id )->get_subtotal() ) );
	}

	public function test_f1_city_toggle_with_a_cut_is_refused_every_time(): void {
		// Arrange.
		list( $order_id, $item_id, $product ) = $this->eleven();
		$this->deny( self::MONEY );
		foreach ( array( 'Rx City', '', 'Rx City', '' ) as $n => $city ) {
			$money = wc_format_decimal( 9.166667 - 0.005 * ( $n + 1 ), 6 );

			// Act.
			$response = $this->push(
				$order_id,
				array( $this->line( $item_id, $product, 1, $money ) ),
				array(
					'billing' => array(
						'country' => $this->base,
						'city'    => $city,
					),
				)
			);

			// Assert.
			$this->assertSame( array( Selling_Guard::DISCOUNTS ), $this->refused( $response ), 'push ' . $n );
			$this->assertSame( '9.166667', $this->decimal( $this->item( $order_id )->get_subtotal() ), 'push ' . $n );
			$this->assertSame( '11.00', $this->gross( $this->item( $order_id ) ), 'push ' . $n );
		}
	}

	public function test_f2_refused_basis_move_with_a_cut_is_refused_for_both(): void {
		// Arrange: born at DE (19%), net 9.243697.
		$this->rates();
		$this->config( true );
		list( $order_id, $item_id, $product, $net ) = $this->born( 'DE', '11', 1 );
		$this->deny( self::MONEY );

		// Act.
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, 1, '9.24' ) ), array(), array( '_woocommerce_pos_tax_based_on' => 'base' ) );

		// Assert.
		$this->assertSame( array( Selling_Guard::DISCOUNTS, Selling_Guard::TAXES ), $this->refused( $response ) );
		$this->assertSame( 'billing', wc_get_order( $order_id )->get_meta( '_woocommerce_pos_tax_based_on' ) );
		$this->assertSame( $this->decimal( $net ), $this->decimal( $this->item( $order_id )->get_subtotal() ) );
		$this->assertSame( '11.00', $this->gross( $this->item( $order_id ) ) );
	}

	public function test_n1_three_new_lines_just_under_the_model_are_refused_and_priced_at_the_model(): void {
		// Arrange.
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		$product = $this->product( '11' );
		$line    = $this->line( 0, $product, 1, '9.1617' );

		// Act.
		$response = $this->create( $this->base, array( $line, $line, $line ) );

		// Assert.
		$this->assertSame( array( Selling_Guard::DISCOUNTS ), $this->refused( $response ) );
		$order = wc_get_order( $this->order_id( $response ) );
		$this->assertSame( array( '9.166667', '9.166667', '9.166667' ), array_map( fn( $item ) => $this->decimal( $item->get_subtotal() ), array_values( $order->get_items() ) ) );
		$this->assertSame( '33.00', wc_format_decimal( $order->get_total(), 2 ) );
	}

	/** One micro-unit off an unchanged line is a cut: the unchanged branch has no tolerance. */
	public function test_unchanged_line_one_micro_unit_under_is_refused(): void {
		// Arrange.
		list( $order_id, $item_id, $product ) = $this->eleven();
		$this->deny( self::MONEY );

		// Act.
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, 1, '9.166666' ) ) );

		// Assert.
		$this->assertSame( array( Selling_Guard::DISCOUNTS ), $this->refused( $response ) );
		$this->assertSame( '9.166667', $this->decimal( $this->item( $order_id )->get_subtotal() ) );
	}

	/**
	 * @dataProvider provide_fr_cuts
	 */
	public function test_fr_side_cut_on_a_move_is_refused_and_put_back( string $from, string $to, string $pushed, string $permission ): void {
		// Arrange: a 1.00 item; the app keeps the stored net on a move.
		$this->rates();
		$this->config( true );
		$from                                       = 'base' === $from ? $this->base : $from;
		list( $order_id, $item_id, $product, $net ) = $this->born( $from, '1.00', 1 );
		$this->deny( self::MONEY );

		// Act: the net pushed as a reprice at the new rate would give it.
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, 1, $pushed ) ), array( 'billing' => array( 'country' => 'base' === $to ? $this->base : $to ) ) );

		// Assert.
		$this->assertSame( array( $permission ), $this->refused( $response ) );
		$this->assertSame( $this->decimal( $net ), $this->decimal( $this->item( $order_id )->get_subtotal() ) );
	}

	public function provide_fr_cuts(): array {
		return array(
			'FR1 19 to 20 at 0.833333' => array( 'DE', 'base', '0.833333', Selling_Guard::DISCOUNTS ),
			'FR2 20 to 19 at 0.840336' => array( 'base', 'DE', '0.840336', Selling_Guard::PRICES ),
		);
	}

	/**
	 * @dataProvider provide_text_money
	 */
	public function test_nn_sn_text_money_on_a_stored_line_is_a_422_and_the_sale_is_unchanged( string $money ): void {
		// Arrange.
		list( $order_id, $item_id, $product ) = $this->eleven();
		$this->deny( self::MONEY );

		// Act.
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, 1, $money ) ) );

		// Assert.
		$this->assert_422( $response, 'wcpos_invalid_money', $money );
		$this->assertSame( '9.166667', $this->decimal( $this->item( $order_id )->get_subtotal() ) );
	}

	/**
	 * @dataProvider provide_text_money
	 */
	public function test_nn_sn_text_money_on_a_new_line_is_a_422( string $money ): void {
		// Arrange.
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );

		// Act.
		$response = $this->create( $this->base, array( $this->line( 0, $this->product( '11' ), 1, $money ) ) );

		// Assert.
		$this->assert_422( $response, 'wcpos_invalid_money', $money );
	}

	public function provide_text_money(): array {
		return array(
			'NN abc'   => array( 'abc' ),
			'SN 1e1'   => array( '1e1' ),
			'SN 1.0e1' => array( '1.0e1' ),
			'SN 0.9e1' => array( '0.9166667e1' ),
		);
	}

	// ---- Acceptance 3 and 3a: the walk keeps the born net. ----

	/**
	 * Walk an incl or excl sale of a 9.99 item, born at $born, through $steps; quantity steps send the #4127 app's bytes
	 * (honest()), the others keep the stored net. After each step the stored ex-tax is the born per-unit net × q within
	 * the app's rounding. Returns the order id, item id and born net.
	 */
	private function walk( bool $incl, string $born, string $moved, array $steps ): array {
		$this->rates();
		$this->config( $incl );
		list( $order_id, $item_id, $product, $net ) = $this->born( $born, '9.99', 1 );
		$q                                          = 1;
		$country                                    = $born;
		foreach ( $steps as $n => $step ) {
			$label = $n . ' ' . $step[0] . ' incl=' . (int) $incl;
			$order = array( 'billing' => array( 'country' => $country ) );
			$meta  = array();
			if ( 'honest qty' === $step[0] ) {
				// The app's own bytes: computeLineItem from P at the sale's current rate.
				$response = $this->push( $order_id, array( $this->line( $item_id, $product, $step[1], $this->net( $country, '9.99', $step[1] ) ) ), $order );
				if ( $incl && $country !== $born ) {
					$this->assert_422( $response, 'wcpos_line_net_changed', $label );
					$this->assertSame( $this->decimal( $this->scaled( $net, 1, $q ) ), $this->decimal( $this->item( $order_id )->get_subtotal() ), 'unchanged ' . $label );
				} else {
					$this->assertSame( array(), $this->refused( $response ), $label );
					$q = $step[1];
				}
				continue;
			}
			if ( 'move' === $step[0] ) {
				$country = $country === $born ? $moved : $born;
				$order   = array( 'billing' => array( 'country' => $country ) );
			} elseif ( 'city' === $step[0] ) {
				$order['billing']['city'] = 'Rx City';
			} elseif ( 'exempt' === $step[0] ) {
				$meta = array( 'is_vat_exempt' => 'yes' );
			}
			$money    = 'qty' === $step[0] ? $this->honest( $order_id, $country, '9.99', $step[1] ) : $this->item( $order_id )->get_subtotal();
			$q        = 'qty' === $step[0] ? $step[1] : $q;
			$response = $this->push( $order_id, array( $this->line( $item_id, $product, $q, $money ) ), $order, $meta );
			$this->assertContains( $response->get_status(), array( 200, 201 ), $label . ' ' . wp_json_encode( $response->get_data() ) );
			$this->assertSame( 'exempt' === $step[0] ? array( Selling_Guard::TAXES ) : array(), $this->refused( $response ), $label );
			$stored = (float) $this->item( $order_id )->get_subtotal();
			$this->assertEqualsWithDelta( (float) $net * $q, $stored, min( ( $q + 1 ) / 2 * 1e-6, 0.004 ) + 1e-9, $label );
		}

		return array( $order_id, $item_id, $net );
	}

	/** @dataProvider provide_incl */
	public function test_sequence_without_permission_keeps_the_born_net( bool $incl ): void {
		// Arrange.
		$this->deny( self::MONEY );

		// Act: born at 7%; 19%; qty 1→2 (the app's bytes, then the scaled value); 2→1; 7%; city; exemption; 1→3→1.
		list( $order_id, , $net ) = $this->walk(
			$incl,
			'FR',
			'DE',
			array( array( 'move' ), array( 'honest qty', 2 ), array( 'qty', 2 ), array( 'qty', 1 ), array( 'move' ), array( 'city' ), array( 'exempt' ), array( 'qty', 3 ), array( 'qty', 1 ) )
		);

		// Assert: net and gross as born.
		$item = $this->item( $order_id );
		$this->assertSame( $this->decimal( $net ), $this->decimal( $item->get_subtotal() ) );
		$this->assertSame( $this->decimal( $net ), $this->decimal( $item->get_total() ) );
		$this->assertSame( $incl ? '9.99' : '10.69', $this->gross( $item ) );
	}

	public function provide_incl(): array {
		return array(
			'incl' => array( true ),
			'excl' => array( false ),
		);
	}

	public function test_walk_7_to_19_qty_1_2_1_back_to_7_keeps_the_net(): void {
		// Arrange.
		$this->deny( self::MONEY );

		// Act: the 1→2 push at the app's bytes is a 422; the scaled value goes through.
		list( $order_id, , $net ) = $this->walk( true, 'FR', 'DE', array( array( 'move' ), array( 'honest qty', 2 ), array( 'qty', 2 ), array( 'qty', 1 ), array( 'move' ) ) );

		// Assert.
		$this->assertSame( '9.336449', $net );
		$this->assertSame( '9.336449', $this->decimal( $this->item( $order_id )->get_subtotal() ) );
		$this->assertSame( '9.99', $this->gross( $this->item( $order_id ) ) );
	}

	public function test_walk_19_to_7_qty_1_2_1_back_to_19_keeps_the_net(): void {
		// Arrange.
		$this->deny( self::MONEY );

		// Act: the app's 1→2 bytes are higher than the scaled net, which needs PRICES: a 422.
		list( $order_id, , $net ) = $this->walk( true, 'DE', 'FR', array( array( 'move' ), array( 'honest qty', 2 ), array( 'qty', 2 ), array( 'qty', 1 ), array( 'move' ) ) );

		// Assert.
		$this->assertSame( '8.394958', $net );
		$this->assertSame( '8.394958', $this->decimal( $this->item( $order_id )->get_subtotal() ) );
		$this->assertSame( '9.99', $this->gross( $this->item( $order_id ) ) );
	}

	/** The app's own qty 1→2→1 bytes after a move, as a holder of $cap pushes them. */
	private function holder_walk( string $born, string $moved, string $cap ): void {
		$this->rates();
		$this->config( true );
		$this->deny( array_values( array_diff( self::MONEY, array( $cap ) ) ) );
		list( $order_id, $item_id, $product, $net ) = $this->born( $born, '9.99', 1 );
		$moves                                      = $this->push( $order_id, array( $this->line( $item_id, $product, 1, $net ) ), array( 'billing' => array( 'country' => $moved ) ) );
		$this->assertSame( array(), $this->refused( $moves ) );
		foreach ( array( 2, 1 ) as $q ) {
			$money    = $this->net( $moved, '9.99', $q );
			$response = $this->push( $order_id, array( $this->line( $item_id, $product, $q, $money ) ), array( 'billing' => array( 'country' => $moved ) ) );
			$this->assert_saved( $response, $order_id, $money, 'qty ' . $q );
		}
	}

	public function test_walk_7_to_19_qty_1_2_1_back_to_7_with_discounts_is_not_refused(): void {
		// DISCOUNTS holders are not affected by W1: the lower net is theirs to give.
		$this->holder_walk( 'FR', 'DE', Selling_Guard::DISCOUNTS );
	}

	public function test_walk_19_to_7_qty_1_2_1_back_to_19_with_prices_is_not_refused(): void {
		// PRICES holders are not affected by W1: the higher net is theirs to set.
		$this->holder_walk( 'DE', 'FR', Selling_Guard::PRICES );
	}

	public function test_w1_on_a_paid_sale_is_kept_not_a_422(): void {
		// Arrange: judged directly with $paid true.
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product ) = $this->born( 'FR', '9.99', 1 );
		$order                                = wc_get_order( $order_id );
		$order->set_billing_country( 'DE' );
		$order->save();
		$money   = $this->net( 'DE', '9.99', 2 );
		$forward = array( 'line_items' => array( $this->line( $item_id, $product, 2, $money ) ) );

		// Act.
		$judged = Selling_Guard::judge( wc_get_order( $order_id ), $forward, true );

		// Assert.
		$this->assertIsArray( $judged );
		$this->assertSame( array( Selling_Guard::DISCOUNTS ), array_column( $judged['refused'], 'permission' ) );
		$this->assertSame( array( true ), array_column( $judged['refused'], 'kept' ) );
		$this->assertSame( $money, $judged['forward']['line_items'][0]['subtotal'] );
	}

	// ---- Round 2 (R2): two exact candidates, no band. ----

	/** Send the stored line at $q with $money and the order fields in $order; it saves unrefused at $money. */
	private function step( int $order_id, int $item_id, \WC_Product $product, $q, string $money, array $order, string $label ): void {
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, $q, $money ) ), $order );
		$this->assert_saved( $response, $order_id, $money, $label );
	}

	private function billing( string $country ): array {
		return array( 'billing' => array( 'country' => $country ) );
	}

	/** @dataProvider provide_incl */
	public function test_r2_whole_qty_honest_pushes_on_an_unmoved_line_are_accepted_at_the_port( bool $incl ): void {
		// Arrange.
		$this->rates();
		$this->config( $incl );
		$this->deny( self::MONEY );
		if ( $incl ) {
			// r( 0.016807 / 2 ) = 0.008404 ≠ 0.008403: the per-unit check alone would refuse this row.
			$this->assertSame( array( '0.008403', '0.016807' ), array( $this->net( 'DE', '0.01', 1 ), $this->net( 'DE', '0.01', 2 ) ) );
		}
		foreach ( array( array( 'FR', '9.99' ), array( 'DE', '9.99' ), array( 'DE', '0.01' ) ) as list( $country, $price ) ) {
			$label                                      = $country . ' ' . $price . ' incl=' . (int) $incl;
			list( $order_id, $item_id, $product, $net ) = $this->born( $country, $price, 1 );

			// Act and assert: q 1→2→1 at the port, then 2→3 on a sale born at q 2.
			foreach ( array( 2, 1 ) as $q ) {
				$this->step( $order_id, $item_id, $product, $q, $this->net( $country, $price, $q ), $this->billing( $country ), $label . ' q ' . $q );
			}
			$this->assertSame( $this->decimal( $net ), $this->decimal( $this->item( $order_id )->get_subtotal() ), $label );
			list( $order_id, $item_id, $product ) = $this->born( $country, $price, 2 );
			$this->step( $order_id, $item_id, $product, 3, $this->net( $country, $price, 3 ), $this->billing( $country ), $label . ' q 2 to 3' );
		}
	}

	/** @dataProvider provide_moved_walks */
	public function test_r2_moved_walk_at_the_apps_anchored_values_keeps_the_born_net( bool $incl, string $born, string $moved, array $anchored ): void {
		// Arrange.
		$this->rates();
		$this->config( $incl );
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product, $net ) = $this->born( $born, '9.99', 1 );

		// Act: move, q 1→2→1 at the #4127 app's bytes, move back.
		$this->step( $order_id, $item_id, $product, 1, $net, $this->billing( $moved ), 'move' );
		foreach ( array( 2, 1 ) as $n => $q ) {
			$money = $this->honest( $order_id, $moved, '9.99', $q );
			$this->assertSame( $anchored[ $n ] ?? $money, $money, 'the app anchors at q ' . $q );
			$this->step( $order_id, $item_id, $product, $q, $money, $this->billing( $moved ), 'q ' . $q );
		}
		$this->step( $order_id, $item_id, $product, 1, $net, $this->billing( $born ), 'move back' );

		// Assert.
		$item = $this->item( $order_id );
		$this->assertSame( $this->decimal( $net ), $this->decimal( $item->get_subtotal() ) );
		$this->assertSame( $incl ? '9.99' : wc_format_decimal( 9.99 * ( 'FR' === $born ? 1.07 : 1.19 ), 2 ), $this->gross( $item ) );
	}

	public function provide_moved_walks(): array {
		return array(
			'incl 7 to 19' => array( true, 'FR', 'DE', array( '18.672898', '9.336449' ) ),
			'incl 19 to 7' => array( true, 'DE', 'FR', array( '16.789916', '8.394958' ) ),
			'excl 7 to 19' => array( false, 'FR', 'DE', array() ),
			'excl 19 to 7' => array( false, 'DE', 'FR', array() ),
		);
	}

	/** @dataProvider provide_incl */
	public function test_r2_move_and_qty_edit_in_one_push_is_accepted_at_the_anchored_value( bool $incl ): void {
		// Arrange.
		$this->rates();
		$this->config( $incl );
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product ) = $this->born( 'FR', '9.99', 1 );
		$money                                = $this->honest( $order_id, 'DE', '9.99', 2 );

		// Act and assert: 7→19 and q 1→2 together.
		$this->assertSame( $incl ? '18.672898' : '19.98', $money );
		$this->step( $order_id, $item_id, $product, 2, $money, $this->billing( 'DE' ), 'move and q 2' );
	}

	public function test_r2_fractional_qty_on_a_moved_line_failing_the_unit_check_is_a_422(): void {
		// Arrange.
		$this->decimal_qty();
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product, $net ) = $this->born( 'FR', '9.99', 1 );
		$this->step( $order_id, $item_id, $product, 1, $net, $this->billing( 'DE' ), 'move' );

		// Act: the anchored 4.668225, whose per-unit is 9.336450, not 9.336449.
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, 0.5, '4.668225' ) ), $this->billing( 'DE' ) );

		// Assert.
		$this->assert_422( $response, 'wcpos_line_net_changed', 'q 0.5' );
		$this->assertSame( '1', $this->decimal( $this->item( $order_id )->get_quantity() ) );
		$this->assertSame( '9.336449', $this->decimal( $this->item( $order_id )->get_subtotal() ) );
	}

	public function test_r2_fractional_qty_on_a_moved_line_passing_the_unit_check_is_accepted(): void {
		// Arrange.
		$this->decimal_qty();
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product, $net ) = $this->born( 'FR', '13.90', 1 );
		$this->assertSame( '12.990654', $net );
		$this->step( $order_id, $item_id, $product, 1, $net, $this->billing( 'DE' ), 'move' );

		// Act and assert.
		$this->step( $order_id, $item_id, $product, 0.5, '6.495327', $this->billing( 'DE' ), 'q 0.5' );
		$this->step( $order_id, $item_id, $product, 1, '12.990654', $this->billing( 'DE' ), 'q 1' );
	}

	public function test_r2_fractional_qty_on_an_unmoved_line_is_accepted_at_the_port(): void {
		// Arrange.
		$this->decimal_qty();
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product, $net ) = $this->born( 'DE', '9.99', 1 );

		// Act and assert.
		foreach ( array( 0.5, 1 ) as $q ) {
			$this->step( $order_id, $item_id, $product, $q, $this->net( 'DE', '9.99', $q ), $this->billing( 'DE' ), 'q ' . $q );
		}
		$this->assertSame( $this->decimal( $net ), $this->decimal( $this->item( $order_id )->get_subtotal() ) );
	}

	/** @dataProvider provide_floor_shrinks */
	public function test_r2_shrink_below_the_quantity_floor_is_a_422( $q, string $money ): void {
		// Arrange.
		$this->decimal_qty();
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product ) = $this->born( 'FR', '9.99', 1 );

		// Act.
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, $q, $money ) ), $this->billing( 'FR' ) );

		// Assert.
		$this->assert_422( $response, 'wcpos_line_quantity_floor', 'q ' . $q );
		$this->assertSame( '1', $this->decimal( $this->item( $order_id )->get_quantity() ) );
		$this->assertSame( '9.336449', $this->decimal( $this->item( $order_id )->get_subtotal() ) );
	}

	public function provide_floor_shrinks(): array {
		return array(
			'a q 0.0009 at the port'     => array( 0.0009, '0.008403' ),
			'P1b q 0.000001 just under'  => array( 0.000001, '0.000009' ),
		);
	}

	public function test_r2_walk_at_the_quantity_floor_bounds_the_gain(): void {
		// Arrange.
		$this->decimal_qty();
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product, $net ) = $this->born( 'FR', '8.69', 1 );
		$this->assertSame( '0.008122', $this->net( 'FR', '8.69', 0.001 ) );

		// Act: shrink at the port, move 7→19, grow at the anchored value.
		$this->step( $order_id, $item_id, $product, 0.001, '0.008122', $this->billing( 'FR' ), 'shrink' );
		$this->step( $order_id, $item_id, $product, 0.001, '0.008122', $this->billing( 'DE' ), 'move' );
		$this->step( $order_id, $item_id, $product, 1, '8.122', $this->billing( 'DE' ), 'grow' );

		// Assert: the gain is the bounded 0.000505 per unit.
		$this->assertSame( '8.121495', $net );
		$this->assertSame( '8.122000', number_format( (float) $this->item( $order_id )->get_subtotal(), 6, '.', '' ) );
	}

	public function test_r2_p2_unmoved_qty_1_2_one_micro_unit_under_is_refused_and_put_back_every_time(): void {
		// Arrange.
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product, $net ) = $this->born( 'FR', '9.99', 1 );

		for ( $n = 0; $n < 20; $n++ ) {
			$q         = 0 === $n % 2 ? 2 : 1;
			$candidate = $this->net( 'FR', '9.99', $q );

			// Act.
			$response = $this->push( $order_id, array( $this->line( $item_id, $product, $q, number_format( (float) $candidate - 1e-6, 6, '.', '' ) ) ), $this->billing( 'FR' ) );

			// Assert.
			$this->assertSame( 200, $response->get_status(), 'push ' . $n . ' ' . wp_json_encode( $response->get_data() ) );
			$this->assertSame( array( Selling_Guard::DISCOUNTS ), $this->refused( $response ), 'push ' . $n );
			$this->assertSame( $this->decimal( $candidate ), $this->decimal( $this->item( $order_id )->get_subtotal() ), 'push ' . $n );
		}
		$this->assertSame( $this->decimal( $net ), $this->decimal( $this->item( $order_id )->get_subtotal() ) );
	}

	public function test_port_writes_a_tiny_amount_as_a_plain_decimal(): void {
		// Arrange.
		$this->rates();
		$this->config( true );

		// Act and assert: P 0.03 at 7% incl, q 0.001.
		$this->assertSame( '0.000028', $this->net( 'FR', '0.03', 0.001 ) );
	}

	public function test_port_writes_a_negative_amount_as_the_apps_string(): void {
		// Arrange.
		$this->rates();
		$this->config( true );

		// Act and assert: JavaScript String(n) for a return line, P 9.99 at 19% incl.
		$this->assertSame( '-8.394958', $this->net( 'DE', '9.99', -1 ) );
		$this->assertSame( '-16.789916', $this->net( 'DE', '9.99', -2 ) );

		// Arrange: excl.
		$this->config( false );

		// Act and assert: excl, and a negative result that rounds to zero is '0', never '-0'.
		$this->assertSame( '-9.99', $this->net( 'DE', '9.99', -1 ) );
		$this->assertSame( '0', $this->net( 'DE', '0.000001', -0.1 ) );
	}

	// ---- Round 2 (R1, N1): a stored line without a reference is judged against its stored money. ----

	/**
	 * A 9.99 sale at FR (net 9.336449) whose stored line has no full reference: $how is 'wc' (created through WooCommerce
	 * with no pos_data), 'v2' (a v2 create with no meta_data), 'price' (a v2 create whose pos_data has a price only) or
	 * 'custom' (a custom item, product 0, with no pos_data). Returns the order id, item id, product and stored net.
	 */
	private function bare( string $how ): array {
		$this->rates();
		$this->config( true );
		$product = $this->product( '9.99' );
		if ( in_array( $how, array( 'wc', 'custom' ), true ) ) {
			list( $order_id, $item_id, $product ) = $this->born( 'FR', '9.99', 1 );
			$item                                 = $this->item( $order_id );
			$item->delete_meta_data( '_woocommerce_pos_data' );
			if ( 'custom' === $how ) {
				$item->set_product_id( 0 );
				$item->set_name( 'Custom' );
			}
			$item->save();
		} else {
			$line = $this->line( 0, $product, 1, $this->net( 'FR', '9.99', 1 ) );
			if ( 'v2' === $how ) {
				unset( $line['meta_data'] );
			} else {
				$line['meta_data'][0]['value'] = wp_json_encode(
					array(
						'price'      => '9.99',
						'tax_status' => 'taxable',
					)
				);
			}
			$response = $this->create( 'FR', array( $line ) );
			$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
			$order_id = $this->order_id( $response );
			$item_id  = $this->item( $order_id )->get_id();
		}
		$item = $this->item( $order_id );
		$this->assertArrayNotHasKey( 'regular_price', (array) Meta_Normalizer::decode_to_array( $item->get_meta( '_woocommerce_pos_data' ) ), 'precondition: no reference' );
		$this->assertSame( 'custom' === $how ? 0 : $product->get_id(), $item->get_product_id(), 'precondition: the product' );

		return array( $order_id, $item_id, $product, $this->decimal( $item->get_subtotal() ) );
	}

	/** @dataProvider provide_bare */
	public function test_r1_price_cut_on_a_line_without_a_reference_is_refused_and_put_back( string $how, string $permission ): void {
		// Arrange.
		list( $order_id, $item_id, $product, $net ) = $this->bare( $how );
		$this->assertSame( '9.336449', $net );
		$this->deny( array_merge( self::MONEY, array( Selling_Guard::CUSTOM_LINES ) ) );
		$line = $this->line( $item_id, $product, 1, '0.009346', '0.01' );
		if ( 'custom' === $how ) {
			$line['product_id'] = 0;
		}

		// Act.
		$response = $this->push( $order_id, array( $line ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $permission ), $this->refused( $response ) );
		$item = $this->item( $order_id );
		$this->assertSame( '9.336449', $this->decimal( $item->get_subtotal() ) );
		$this->assertSame( '9.336449', $this->decimal( $item->get_total() ) );
		$this->assertSame( '9.99', $this->gross( $item ) );
	}

	public function provide_bare(): array {
		return array(
			'P3a wc/v3 create, no pos_data' => array( 'wc', Selling_Guard::DISCOUNTS ),
			'P3b v2 create, no meta_data'   => array( 'v2', Selling_Guard::DISCOUNTS ),
			'P3c price-only pos_data'       => array( 'price', Selling_Guard::DISCOUNTS ),
			'P18 custom line, no pos_data'  => array( 'custom', Selling_Guard::CUSTOM_LINES ),
		);
	}

	public function test_r1_honest_qty_edit_on_a_line_without_a_reference_is_accepted_at_the_anchored_value(): void {
		// Arrange.
		list( $order_id, $item_id, $product ) = $this->bare( 'wc' );
		$this->deny( self::MONEY );

		// Act and assert: r( r( 9.336449 / 1 ) × 2 ).
		$this->step( $order_id, $item_id, $product, 2, '18.672898', array(), 'q 2' );
	}

	public function test_r1_qty_edit_cut_on_a_line_without_a_reference_is_put_back_at_the_anchored_value(): void {
		// Arrange.
		list( $order_id, $item_id, $product ) = $this->bare( 'wc' );
		$this->deny( self::MONEY );

		// Act.
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, 2, '18.67' ) ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( Selling_Guard::DISCOUNTS ), $this->refused( $response ) );
		$this->assertSame( '18.672898', $this->decimal( $this->item( $order_id )->get_subtotal() ) );
	}

	public function test_n1_p3d_qty_edit_cut_with_no_tax_move_is_put_back_not_a_422(): void {
		// Arrange: a line without a reference, pushed with no pos_data.
		list( $order_id, $item_id, $product ) = $this->bare( 'wc' );
		$this->deny( self::MONEY );
		$cut = $this->line( $item_id, $product, 1, '0.009346' );
		unset( $cut['meta_data'] );
		$first = $this->push( $order_id, array( $cut ) );
		$this->assertSame( array( Selling_Guard::DISCOUNTS ), $this->refused( $first ) );
		$this->assertSame( '9.336449', $this->decimal( $this->item( $order_id )->get_subtotal() ) );
		$cut = $this->line( $item_id, $product, 2, '0.01' );
		unset( $cut['meta_data'] );

		// Act: the second push, q 1→2 at 0.01.
		$response = $this->push( $order_id, array( $cut ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( Selling_Guard::DISCOUNTS ), $this->refused( $response ) );
		$this->assertSame( '18.672898', $this->decimal( $this->item( $order_id )->get_subtotal() ) );
	}

	// ---- Round 2b: signed quantities, return lines, sign flips and (i) always open. ----

	/** $value at the app's precision, rp places. */
	private function six( $value ): string {
		return number_format( (float) $value, max( wc_get_price_decimals() + 2, 6 ), '.', '' );
	}

	/** A sale born at $country with one return line of $price × $qty ($qty < 0), its money at rp places. */
	private function born_return( string $country, string $price, $qty ): array {
		list( $order_id, $item_id, $product, $net ) = $this->born( $country, $price, $qty );
		$net                                        = $this->six( $net );
		$item                                       = $this->item( $order_id );
		$item->set_subtotal( $net );
		$item->set_total( $net );
		$item->save();
		$order = wc_get_order( $order_id );
		$order->calculate_totals();
		$order->save();
		$this->assertSame( $this->decimal( $qty ), $this->decimal( $this->item( $order_id )->get_quantity() ), 'precondition: a return line' );

		return array( $order_id, $item_id, $product, $net );
	}

	/** The push was saved with the line refused $permission and put back to $money. */
	private function assert_put_back( $response, int $order_id, string $permission, string $money, string $label ): void {
		$this->assertSame( 200, $response->get_status(), $label . ' ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $permission ), $this->refused( $response ), $label );
		$this->assertSame( $this->six( $money ), $this->six( $this->item( $order_id )->get_subtotal() ), 'subtotal ' . $label );
		$this->assertSame( $this->six( $money ), $this->six( $this->item( $order_id )->get_total() ), 'total ' . $label );
	}

	public function test_r2b_return_line_minus_1_to_minus_2_at_the_port_is_accepted_and_a_cut_is_put_back(): void {
		// Arrange.
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		$port = $this->six( $this->net( 'DE', '9.99', -2 ) );
		$this->assertSame( '-16.789916', $port, 'the port keeps the sign' );
		list( $order_id, $item_id, $product, $net ) = $this->born_return( 'DE', '9.99', -1 );
		$this->assertSame( '-8.394958', $net );

		// Act and assert: the honest (ii) push.
		$this->step( $order_id, $item_id, $product, -2, $port, $this->billing( 'DE' ), 'q -1 to -2' );

		// Arrange: a cut, one micro-unit more negative.
		list( $order_id, $item_id, $product ) = $this->born_return( 'DE', '9.99', -1 );

		// Act.
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, -2, '-16.789917' ) ), $this->billing( 'DE' ) );

		// Assert: refused DISCOUNTS and put back to port( 9.99, -2 ), not a 422.
		$this->assert_put_back( $response, $order_id, Selling_Guard::DISCOUNTS, $port, 'cut' );
		$this->assertSame( '-16.789916', $this->item( $order_id )->get_subtotal(), 'the put-back subtotal is the app\'s string' );
	}

	public function test_r2b_return_line_minus_2_to_minus_1_at_the_port_is_accepted(): void {
		// Arrange.
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product ) = $this->born_return( 'DE', '9.99', -2 );

		// Act and assert.
		$this->step( $order_id, $item_id, $product, -1, $this->six( $this->net( 'DE', '9.99', -1 ) ), $this->billing( 'DE' ), 'q -2 to -1' );
	}

	public function test_r2b_fractional_return_on_an_unmoved_line_is_accepted_at_the_port(): void {
		// Arrange.
		$this->decimal_qty();
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product ) = $this->born_return( 'DE', '9.99', -1 );

		// Act and assert.
		$this->step( $order_id, $item_id, $product, -0.5, $this->six( $this->net( 'DE', '9.99', -0.5 ) ), $this->billing( 'DE' ), 'q -1 to -0.5' );
	}

	public function test_r2b_fractional_return_on_a_moved_line_failing_the_unit_check_is_a_422(): void {
		// Arrange: the negated round-2 row (+1 to +0.5 at 4.668225).
		$this->decimal_qty();
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product, $net ) = $this->born_return( 'FR', '9.99', -1 );
		$this->assertSame( '-9.336449', $net );
		$this->step( $order_id, $item_id, $product, -1, $net, $this->billing( 'DE' ), 'move' );

		// Act: the anchored -4.668225, whose per-unit is 9.336450, not 9.336449.
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, -0.5, '-4.668225' ) ), $this->billing( 'DE' ) );

		// Assert.
		$this->assert_422( $response, 'wcpos_line_net_changed', 'q -0.5' );
		$this->assertSame( '-1', $this->decimal( $this->item( $order_id )->get_quantity() ) );
		$this->assertSame( '-9.336449', $this->six( $this->item( $order_id )->get_subtotal() ) );
	}

	public function test_r2b_quantity_floor_is_on_the_absolute_quantity(): void {
		// Arrange.
		$this->decimal_qty();
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product ) = $this->born_return( 'DE', '9.99', -1 );

		// Act: -1 to -0.0009, |q| under the floor.
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, -0.0009, $this->six( $this->net( 'DE', '9.99', -0.0009 ) ) ) ), $this->billing( 'DE' ) );

		// Assert: a floor; -1 to -2 is not one.
		$this->assert_422( $response, 'wcpos_line_quantity_floor', 'q -0.0009' );
		$this->assertSame( '-1', $this->decimal( $this->item( $order_id )->get_quantity() ) );
		$this->step( $order_id, $item_id, $product, -2, $this->six( $this->net( 'DE', '9.99', -2 ) ), $this->billing( 'DE' ), 'q -1 to -2' );
	}

	public function test_r2b_return_line_without_a_reference_cut_is_put_back_to_the_signed_anchored_value(): void {
		// Arrange: a P3a-style return line, born at q -1 with no pos_data.
		$this->rates();
		$this->config( true );
		list( $order_id, $item_id, $product, $net ) = $this->born_return( 'FR', '9.99', -1 );
		$item                                       = $this->item( $order_id );
		$item->delete_meta_data( '_woocommerce_pos_data' );
		$item->save();
		$this->assertSame( '-9.336449', $net );
		$this->deny( self::MONEY );

		// Act: -1 to -2, one micro-unit more negative than r( r( -9.336449 / -1 ) × -2 ).
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, -2, '-18.672899' ) ) );

		// Assert.
		$this->assert_put_back( $response, $order_id, Selling_Guard::DISCOUNTS, '-18.672898', 'cut' );
	}

	/** A sign flip goes through the candidates (round 2e, ruling A1): an arbitrary subtotal is a miss against (ii). */
	public function test_r2b_sign_flip_at_the_stored_price_is_judged_by_the_candidates(): void {
		// Arrange.
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product ) = $this->born( 'DE', '9.99', 1 );

		// Act: q 1 to -1 at an arbitrary subtotal.
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, -1, '-1000.00' ) ), $this->billing( 'DE' ) );

		// Assert: refused DISCOUNTS and put back to (ii) port( 9.99, -1 ).
		$this->assert_put_back( $response, $order_id, Selling_Guard::DISCOUNTS, '-8.394958', 'q 1 to -1' );
	}

	/**
	 * The reference checks run for every line; a flip whose pushed price moved is judged as any other line, at Line_Port
	 * at its price (round 2e, A1), and put back to the reference at the pushed quantity.
	 */
	public function test_r2b_sign_flip_with_a_price_cut_is_refused_discounts_and_put_back(): void {
		// Arrange.
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product ) = $this->born( 'DE', '9.99', 1 );

		// Act: q 1 to -1 with pos_data price 5.00, under the reference 9.99.
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, -1, '-1000.00', '5.00' ) ), $this->billing( 'DE' ) );

		// Assert: put back to the reference at the pushed quantity.
		$this->assert_put_back( $response, $order_id, Selling_Guard::DISCOUNTS, '-8.394958', 'flip with a cut' );
		$this->assertSame( '9.99', ( (array) Meta_Normalizer::decode_to_array( $this->item( $order_id )->get_meta( '_woocommerce_pos_data' ) ) )['price'] ?? null );
	}

	/** A return flipped to a sale goes through the candidates (round 2e, A1): honest at (ii), an arbitrary subtotal put back to it. */
	public function test_r2b_return_flipped_to_a_sale_is_judged_by_the_candidates(): void {
		// Arrange.
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product ) = $this->born_return( 'DE', '9.99', -1 );

		// Act and assert: q -1 to 1 at (ii) is accepted.
		$this->step( $order_id, $item_id, $product, 1, '8.394958', $this->billing( 'DE' ), 'q -1 to 1 honest' );

		// Arrange.
		list( $order_id, $item_id, $product ) = $this->born_return( 'DE', '9.99', -1 );

		// Act: q -1 to 1 at an arbitrary subtotal.
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, 1, '0.01' ) ), $this->billing( 'DE' ) );

		// Assert.
		$this->assert_put_back( $response, $order_id, Selling_Guard::DISCOUNTS, '8.394958', 'q -1 to 1 at 0.01' );
	}

	/**
	 * Quantity "0.0" is not a removal marker: its subtotal and total must both be 0 (round 2e, A2). Sent as a string, as a
	 * float 0.0 goes on the wire as the integer 0 (json_encode() drops the fraction), the removal marker. Decimal quantities on:
	 * without them wc/v3's integer schema makes "0.0" an integer 0, a removal.
	 */
	public function test_r2b_quantity_to_decimal_zero_needs_no_money(): void {
		// Arrange.
		$this->decimal_qty();
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product ) = $this->born( 'DE', '9.99', 1 );

		// Act: quantity "0.0" at 5.00.
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, '0.0', '5.00' ) ), $this->billing( 'DE' ) );

		// Assert: a 422, the line as stored; at 0 it goes through.
		$this->assert_422( $response, 'wcpos_line_net_changed', 'q "0.0" at 5.00' );
		$this->assertSame( '1', $this->decimal( $this->item( $order_id )->get_quantity() ) );
		$this->step( $order_id, $item_id, $product, '0.0', '0', $this->billing( 'DE' ), 'q "0.0" at 0' );
	}

	/** Unmoved P 0.01 at 19%, q 1 to 2: (ii) port( 2 ) = 0.016807 and (i) r( 0.008403 × 2 ) = 0.016806 are both open. */
	public function test_r2b_anchored_candidate_is_open_beside_the_unmoved_one(): void {
		// Arrange.
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		$this->assertSame( array( '0.008403', '0.016807' ), array( $this->net( 'DE', '0.01', 1 ), $this->net( 'DE', '0.01', 2 ) ) );

		// Act and assert: each candidate is accepted as pushed.
		foreach ( array( '0.016806', '0.016807' ) as $money ) {
			list( $order_id, $item_id, $product ) = $this->born( 'DE', '0.01', 1 );
			$this->step( $order_id, $item_id, $product, 2, $money, $this->billing( 'DE' ), 'q 2 at ' . $money );
		}

		// Act: under both.
		list( $order_id, $item_id, $product ) = $this->born( 'DE', '0.01', 1 );
		$response                             = $this->push( $order_id, array( $this->line( $item_id, $product, 2, '0.016805' ) ), $this->billing( 'DE' ) );

		// Assert: judged against (ii) and put back to it.
		$this->assert_put_back( $response, $order_id, Selling_Guard::DISCOUNTS, '0.016807', 'q 2 at 0.016805' );
	}

	/** Unmoved P 0.01 at 19%, q 1 to 100: 0.840320 lies between (i) 0.8403 and (ii) 0.840336, so the side is (ii)'s. */
	public function test_r2b_a_miss_between_the_candidates_is_judged_against_the_open_one(): void {
		// Arrange.
		$this->rates();
		$this->config( true );
		$unit = $this->net( 'DE', '0.01', 1 );
		$this->assertSame( array( '0.008403', '0.840336' ), array( $unit, $this->net( 'DE', '0.01', 100 ) ) );
		$this->assertSame( '0.8403', $this->decimal( $this->scaled( $unit, 1, 100 ) ), '(i)' );

		// A: under (ii), so a discount; DISCOUNTS is held.
		$this->deny( array( Selling_Guard::PRICES, Selling_Guard::TAXES ) );
		list( $order_id, $item_id, $product ) = $this->born( 'DE', '0.01', 1 );
		$this->step( $order_id, $item_id, $product, 100, '0.840320', $this->billing( 'DE' ), 'A: q 100 at 0.840320' );
		$this->assertSame( '0.840320', $this->item( $order_id )->get_subtotal(), 'A: accepted as pushed' );

		// B: the same push without DISCOUNTS.
		$this->deny( array( Selling_Guard::DISCOUNTS, Selling_Guard::TAXES ) );
		list( $order_id, $item_id, $product ) = $this->born( 'DE', '0.01', 1 );
		$response                             = $this->push( $order_id, array( $this->line( $item_id, $product, 100, '0.840320' ) ), $this->billing( 'DE' ) );

		// Assert: refused DISCOUNTS and put back to (ii).
		$this->assert_put_back( $response, $order_id, Selling_Guard::DISCOUNTS, '0.840336', 'B: q 100 at 0.840320' );
	}

	public function test_r2b_put_back_without_a_reference_writes_the_rounded_anchored_value(): void {
		// Arrange: a no-reference line at q 3, subtotal 10.
		$this->rates();
		$this->config( true );
		list( $order_id, $item_id, $product ) = $this->born( 'FR', '9.99', 3 );
		$item                                 = $this->item( $order_id );
		$item->set_subtotal( '10.000000' );
		$item->set_total( '10.000000' );
		$item->save();
		$order = wc_get_order( $order_id );
		$order->calculate_totals();
		$order->save();
		$item = $this->item( $order_id );
		$item->delete_meta_data( '_woocommerce_pos_data' );
		$item->save();
		$this->deny( self::MONEY );

		// Act: q 3 to 2 with a cut. The stored price 10 / 3 is a float the helper's REST read hashes apart from
		// the push lane, so the push rebases on the server's currentRevision, as a till does after a 409.
		$payload  = array(
			'line_items' => array( $this->line( $item_id, $product, 2, '6.000000' ) ),
			'meta_data'  => $this->entries( array() ),
		);
		$stale    = $this->push( $order_id, $payload['line_items'] );
		$response = 409 === $stale->get_status() ? $this->envelope( 'update', $payload, $stale->get_data()['currentRevision'] ) : $stale;

		// Assert: r( r( 10 / 3 ) × 2 ) = r( 3.333333 × 2 ), not the unrounded 10 × 2 / 3 = 6.666667.
		$this->assert_put_back( $response, $order_id, Selling_Guard::DISCOUNTS, '6.666666', 'q 2 cut' );
	}

	// ---- Round 2e: sign flips, zero quantities and omitted money fields. ----

	/** $line without the money $fields, as a push that omits them. */
	private function omit( array $line, array $fields = array( 'subtotal', 'total' ) ): array {
		return array_diff_key( $line, array_flip( $fields ) );
	}

	/** A DE sale of 9.99 born at q 0 (money 0), with its pos_data reference or, without $reference, none. */
	private function born_zero( bool $reference ): array {
		$this->rates();
		$this->config( true );
		list( $order_id, $item_id, $product, $net ) = $this->born( 'DE', '9.99', 0 );
		if ( ! $reference ) {
			$item = $this->item( $order_id );
			$item->delete_meta_data( '_woocommerce_pos_data' );
			$item->save();
		}
		$item = $this->item( $order_id );
		$this->assertSame( array( '0', '0', '0' ), array( $this->decimal( $item->get_quantity() ), $this->decimal( $net ), $this->decimal( $item->get_subtotal() ) ), 'precondition: q 0, money 0' );

		return array( $order_id, $item_id, $product );
	}

	/** The push, rebased once on the server's currentRevision after a 409, as a till does: a float quantity hashes apart from the helper's REST read. */
	private function push_rebased( int $order_id, array $lines, array $order ) {
		$stale = $this->push( $order_id, $lines, $order );
		if ( 409 !== $stale->get_status() ) {
			return $stale;
		}
		$payload = array(
			'line_items' => $lines,
			'meta_data'  => $this->entries( array() ),
		);

		return $this->envelope( 'update', $payload + $order, $stale->get_data()['currentRevision'] );
	}

	/** A FR sale of 9.99 born at $q and moved to DE: its stored money is not port( 9.99, $q ) at DE, so (ii) is closed. */
	private function born_moved( $q ): array {
		$this->rates();
		$this->config( true );
		list( $order_id, $item_id, $product, $net ) = $this->born( 'FR', '9.99', $q );
		$this->assert_saved( $this->push_rebased( $order_id, array( $this->line( $item_id, $product, $q, $net ) ), $this->billing( 'DE' ) ), $order_id, $net, 'move' );
		$this->assertNotSame( $this->six( $net ), $this->six( $this->net( 'DE', '9.99', $q ) ), 'precondition: (ii) closed' );

		return array( $order_id, $item_id, $product, $net );
	}

	public function test_r2e_two_push_sign_flip_bypass_is_refused_on_both_pushes(): void {
		// Arrange: born honestly at q 1, so (ii) is open.
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product ) = $this->born( 'DE', '9.99', 1 );

		// Act: push 1, q 1 to -1 at -1000.00.
		$first = $this->push( $order_id, array( $this->line( $item_id, $product, -1, '-1000.00' ) ), $this->billing( 'DE' ) );

		// Assert: refused DISCOUNTS and put back to (ii) port( 9.99, -1 ), never -1000.
		$this->assert_put_back( $first, $order_id, Selling_Guard::DISCOUNTS, $this->net( 'DE', '9.99', -1 ), 'push 1' );

		// Act: push 2, from what push 1 left, q -1 to 1 at 0.01.
		$second = $this->push( $order_id, array( $this->line( $item_id, $product, 1, '0.01' ) ), $this->billing( 'DE' ) );

		// Assert: refused too, put back to (ii) port( 9.99, 1 ), never 0.01.
		$this->assert_put_back( $second, $order_id, Selling_Guard::DISCOUNTS, '8.394958', 'push 2' );
	}

	public function test_r2e_two_push_sign_flip_bypass_with_the_unmoved_candidate_closed_is_a_422(): void {
		// Arrange: born at FR and moved to DE, so only (i) is open.
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product, $net ) = $this->born_moved( 1 );

		// Act: push 1, q 1 to -1 at -1000.00.
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, -1, '-1000.00' ) ), $this->billing( 'DE' ) );

		// Assert: a 422, the line as stored.
		$this->assert_422( $response, 'wcpos_line_net_changed', 'push 1' );
		$this->assertSame( '1', $this->decimal( $this->item( $order_id )->get_quantity() ) );
		$this->assertSame( $this->six( $net ), $this->six( $this->item( $order_id )->get_subtotal() ) );
	}

	public function test_r2e_honest_sign_flips_are_accepted_as_pushed(): void {
		// Arrange.
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		$this->assertSame( '-8.394958', $this->six( $this->net( 'DE', '9.99', -1 ) ), '(i) -S is (ii) at q -1' );
		$this->assertSame( '-16.789916', $this->six( $this->net( 'DE', '9.99', -2 ) ), '(i) -S is (ii) at q -2' );

		// Act and assert: 1 to -1 and 2 to -2 at (i) = -S.
		foreach ( array_combine( array( 1, 2 ), array( '-8.394958', '-16.789916' ) ) as $q => $money ) {
			list( $order_id, $item_id, $product ) = $this->born( 'DE', '9.99', $q );
			$this->step( $order_id, $item_id, $product, -$q, $money, $this->billing( 'DE' ), 'q ' . $q . ' to -' . $q );
		}

		// Act and assert: with (ii) closed, 1 to -1 at (i) = -S alone.
		list( $order_id, $item_id, $product, $net ) = $this->born_moved( 1 );
		$this->step( $order_id, $item_id, $product, -1, '-' . $this->six( $net ), $this->billing( 'DE' ), 'moved q 1 to -1' );
	}

	public function test_r2e_fractional_sign_flip_at_the_anchored_value_is_accepted(): void {
		// Arrange: (ii) closed, so the push is judged at (i) and its unit check.
		$this->decimal_qty();
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product, $net ) = $this->born_moved( 1.5 );
		$unit  = Line_Port::round_half_up( (float) $net / 1.5, 6 );
		$money = $this->six( Line_Port::round_half_up( $unit * -1.5, 6 ) );
		$this->assertSame( $this->six( $unit ), $this->six( Line_Port::round_half_up( (float) $money / -1.5, 6 ) ), 'precondition: the unit check holds' );

		// Act and assert.
		$this->assert_saved( $this->push_rebased( $order_id, array( $this->line( $item_id, $product, -1.5, $money ) ), $this->billing( 'DE' ) ), $order_id, $money, 'q 1.5 to -1.5' );
	}

	/**
	 * Quantities as strings: a float 0.0 goes on the wire as the integer 0, the removal marker. Decimal quantities on:
	 * without them wc/v3's integer schema makes "0" an integer 0, a removal.
	 *
	 * @dataProvider provide_zero_pushes
	 */
	public function test_r2e_quantity_3_to_0_needs_zero_money( $q, array $money, ?string $error ): void {
		// Arrange.
		$this->decimal_qty();
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product, $net ) = $this->born( 'DE', '9.99', 3 );
		$line = array_merge( $this->line( $item_id, $product, $q, '0' ), $money );

		// Act.
		$response = $this->push( $order_id, array( $line ), $this->billing( 'DE' ) );

		// Assert.
		if ( null === $error ) {
			$this->assert_saved( $response, $order_id, '0', 'q 3 to 0' );
			$this->assertSame( '0', $this->decimal( $this->item( $order_id )->get_quantity() ) );
			return;
		}
		$this->assert_422( $response, $error, 'q 3 to 0' );
		$this->assertSame( array( '3', $this->decimal( $net ) ), array( $this->decimal( $this->item( $order_id )->get_quantity() ), $this->decimal( $this->item( $order_id )->get_subtotal() ) ) );
	}

	public function provide_zero_pushes(): array {
		$money = static fn( $subtotal, $total ) => array(
			'subtotal' => $subtotal,
			'total'    => $total,
		);
		return array(
			'"0.0" at 0'                  => array( '0.0', $money( '0', '0' ), null ),
			'"0.0" at 0.000000'           => array( '0.0', $money( '0.000000', '0.000000' ), null ),
			'"0" at 0'                    => array( '0', $money( '0', '0' ), null ),
			'"0.0" at subtotal 0.01'      => array( '0.0', $money( '0.01', '0.01' ), 'wcpos_line_net_changed' ),
			'"0" at subtotal 0.01'        => array( '0', $money( '0.01', '0.01' ), 'wcpos_line_net_changed' ),
			'"0.0" at total 0.01 only'    => array( '0.0', $money( '0', '0.01' ), 'wcpos_line_net_changed' ),
			'"0.0" at subtotal 0.01 only' => array( '0.0', $money( '0.01', '0' ), 'wcpos_line_net_changed' ),
		);
	}

	public function test_r2e_quantity_0_to_2_with_a_reference_is_judged_at_the_port(): void {
		// Arrange.
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product ) = $this->born_zero( true );
		$port                                 = $this->net( 'DE', '9.99', 2 );
		$this->assertSame( '16.789916', $port );

		// Act and assert: at port( 9.99, 2 ), accepted as pushed.
		$this->step( $order_id, $item_id, $product, 2, $port, $this->billing( 'DE' ), 'q 0 to 2' );

		// Arrange.
		list( $order_id, $item_id, $product ) = $this->born_zero( true );

		// Act: one micro-unit under.
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, 2, '16.789915' ) ), $this->billing( 'DE' ) );

		// Assert: refused DISCOUNTS and put back to the port.
		$this->assert_put_back( $response, $order_id, Selling_Guard::DISCOUNTS, $port, 'q 0 to 2 under' );

		// Arrange.
		list( $order_id, $item_id, $product ) = $this->born_zero( true );

		// Act: at 0, the stored money scaled; (i) is not open from quantity 0.
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, 2, '0' ) ), $this->billing( 'DE' ) );

		// Assert: refused DISCOUNTS and put back to the port.
		$this->assert_put_back( $response, $order_id, Selling_Guard::DISCOUNTS, $port, 'q 0 to 2 at 0' );
	}

	public function test_r2e_quantity_0_to_2_without_a_reference_is_a_422(): void {
		// Arrange.
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product ) = $this->born_zero( false );

		// Act.
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, 2, $this->net( 'DE', '9.99', 2 ) ) ), $this->billing( 'DE' ) );

		// Assert.
		$this->assert_422( $response, 'wcpos_line_net_changed', 'q 0 to 2' );
		$this->assertSame( '0', $this->decimal( $this->item( $order_id )->get_quantity() ) );
	}

	public function test_r2e_cashier_with_prices_and_discounts_is_untouched_by_flips_and_zero_quantities(): void {
		// Arrange: only TAXES denied.
		$this->rates();
		$this->config( true );
		$this->deny( array( Selling_Guard::TAXES ) );
		$this->decimal_qty(); // So "0" is a quantity, not a removal.

		// Act and assert: the flip at -1000.00, accepted as pushed.
		list( $order_id, $item_id, $product ) = $this->born( 'DE', '9.99', 1 );
		$this->step( $order_id, $item_id, $product, -1, '-1000.00', $this->billing( 'DE' ), 'flip' );

		// Act and assert: q 3 to "0" at 0.01.
		list( $order_id, $item_id, $product ) = $this->born( 'DE', '9.99', 3 );
		$this->step( $order_id, $item_id, $product, '0', '0.01', $this->billing( 'DE' ), 'q 3 to 0' );

		// Act and assert: q 0 to 2 with no reference.
		list( $order_id, $item_id, $product ) = $this->born_zero( false );
		$this->step( $order_id, $item_id, $product, 2, '16.789916', $this->billing( 'DE' ), 'q 0 to 2' );
	}

	/** @dataProvider provide_omitted_money */
	public function test_r2e_quantity_edit_with_an_omitted_money_field_is_a_422( $from, $to, array $omitted ): void {
		// Arrange.
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product, $net ) = $this->born( 'DE', '9.99', $from );
		$line                                       = $this->omit( $this->line( $item_id, $product, $to, $this->net( 'DE', '9.99', $to ) ), $omitted );

		// Act.
		$response = $this->push( $order_id, array( $line ), $this->billing( 'DE' ) );

		// Assert: a 422, the line as stored.
		$this->assert_422( $response, 'wcpos_line_net_changed', wp_json_encode( $omitted ) );
		$item = $this->item( $order_id );
		$this->assertSame( array( $this->decimal( $from ), $this->decimal( $net ), $this->decimal( $net ) ), array( $this->decimal( $item->get_quantity() ), $this->decimal( $item->get_subtotal() ), $this->decimal( $item->get_total() ) ) );
	}

	public function provide_omitted_money(): array {
		return array(
			'1 to 100, no money'          => array( 1, 100, array( 'subtotal', 'total' ) ),
			'1 to 100, total omitted'     => array( 1, 100, array( 'total' ) ),
			'1 to 100, subtotal omitted'  => array( 1, 100, array( 'subtotal' ) ),
			'1 to -1, no money'           => array( 1, -1, array( 'subtotal', 'total' ) ),
		);
	}

	public function test_r2e_no_quantity_change_and_no_money_is_untouched(): void {
		// Arrange.
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product, $net ) = $this->born( 'DE', '9.99', 2 );

		// Act: q 2 to 2, no money keys.
		$response = $this->push( $order_id, array( $this->omit( $this->line( $item_id, $product, 2, $net ) ) ), $this->billing( 'DE' ) );

		// Assert.
		$this->assert_saved( $response, $order_id, $net, 'q 2 to 2' );
		$this->assertSame( '2', $this->decimal( $this->item( $order_id )->get_quantity() ) );
	}

	public function test_r2e_quantity_edit_with_both_money_fields_at_the_candidate_is_accepted(): void {
		// Arrange.
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product ) = $this->born( 'DE', '9.99', 1 );

		// Act and assert: 1 to 100 at (ii) in both fields.
		$this->step( $order_id, $item_id, $product, 100, $this->net( 'DE', '9.99', 100 ), $this->billing( 'DE' ), 'q 1 to 100' );
	}

	/**
	 * Round 2f (F3a): stored coupons alone no longer make a push subtotal-only; only coupon_lines that all resolve do. So on
	 * a sale with a stored coupon and no coupon_lines the omitted total is judged as the stored value it keeps: 1 to 100
	 * with the subtotal at (ii) and no total is a 422, the line as stored.
	 */
	public function test_r2e_omitted_total_on_a_sale_with_a_stored_coupon_is_judged_as_stored(): void {
		// Arrange.
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		\Automattic\WooCommerce\RestApi\UnitTests\Helpers\CouponHelper::create_coupon(
			'r2etenpct',
			'publish',
			array(
				'discount_type' => 'percent',
				'coupon_amount' => '10',
			)
		);
		list( $order_id, $item_id, $product, $net ) = $this->born( 'DE', '9.99', 1 );
		$order                                      = wc_get_order( $order_id );
		$this->assertTrue( $order->apply_coupon( 'r2etenpct' ) );
		$order->save();
		$this->assertSame( $this->decimal( $net ), $this->decimal( $this->item( $order_id )->get_subtotal() ), 'precondition: (ii) open' );
		$this->assertNotEmpty( wc_get_order( $order_id )->get_coupons(), 'precondition: a coupon' );
		$money = $this->net( 'DE', '9.99', 100 );

		// Act.
		$response = $this->push( $order_id, array( $this->omit( $this->line( $item_id, $product, 100, $money ), array( 'total' ) ) ), $this->billing( 'DE' ) );

		// Assert: a 422, the line as stored.
		$this->assert_422( $response, 'wcpos_line_net_changed', 'q 1 to 100, total omitted' );
		$this->assertSame( array( '1', $this->decimal( $net ) ), array( $this->decimal( $this->item( $order_id )->get_quantity() ), $this->decimal( $this->item( $order_id )->get_subtotal() ) ) );
	}

	public function test_r2e_cashier_with_prices_and_discounts_is_untouched_by_omitted_money(): void {
		// Arrange: only TAXES denied.
		$this->rates();
		$this->config( true );
		$this->deny( array( Selling_Guard::TAXES ) );
		list( $order_id, $item_id, $product, $net ) = $this->born( 'DE', '9.99', 1 );

		// Act: 1 to 100, no money keys.
		$response = $this->push( $order_id, array( $this->omit( $this->line( $item_id, $product, 100, $net ) ) ), $this->billing( 'DE' ) );

		// Assert: accepted; wc/v3 keeps the stored money at q 100.
		$this->assert_saved( $response, $order_id, $net, 'q 1 to 100' );
		$this->assertSame( '100', $this->decimal( $this->item( $order_id )->get_quantity() ) );
	}

	// ---- Round 2f: new return lines, custom lines, the unit check, coupon mode, F4. ----

	/** The sale's Tax_State at $country, as net() builds it, for a direct judge_prices() call. */
	private function state( string $country ): Tax_State {
		$location = array(
			'country'  => $country,
			'state'    => '',
			'postcode' => '',
			'city'     => '',
		);

		return new Tax_State( $location, 'billing', false, wc_prices_include_tax(), wc_get_price_decimals() );
	}

	/** A published store coupon of $amount percent; returns its post id. */
	private function coupon( string $code, string $amount = '10' ): int {
		$coupon = \Automattic\WooCommerce\RestApi\UnitTests\Helpers\CouponHelper::create_coupon(
			$code,
			'publish',
			array(
				'discount_type' => 'percent',
				'coupon_amount' => $amount,
			)
		);

		return $coupon->get_id();
	}

	/** born() with the store coupon $code applied: returns the order id, item id, product, net and the discounted stored total. */
	private function coupon_sale( string $country, string $price, $qty, string $code ): array {
		list( $order_id, $item_id, $product, $net ) = $this->born( $country, $price, $qty );
		$order                                      = wc_get_order( $order_id );
		$this->assertTrue( $order->apply_coupon( $code ) );
		$order->save();
		$total = (string) $this->item( $order_id )->get_total();
		$this->assertNotSame( $this->decimal( $net ), $this->decimal( $total ), 'precondition: the coupon discounts the line' );

		return array( $order_id, $item_id, $product, $net, $total );
	}

	/** The stored coupon item's id. */
	private function coupon_item_id( int $order_id ): int {
		$coupons = array_values( wc_get_order( $order_id )->get_coupons() );
		$this->assertCount( 1, $coupons );

		return $coupons[0]->get_id();
	}

	/** The line's [quantity, subtotal, total] as decimals. */
	private function money_of( int $order_id ): array {
		$item = $this->item( $order_id );

		return array( $this->decimal( $item->get_quantity() ), $this->decimal( $item->get_subtotal() ), $this->decimal( $item->get_total() ) );
	}

	/** The stored per-unit $money × $q at the app's precision, the anchored candidate (i). */
	private function anchored( $money, $from, $to ): string {
		$rp = max( wc_get_price_decimals() + 2, 6 );

		return $this->six( Line_Port::round_half_up( Line_Port::round_half_up( (float) $money / $from, $rp ) * $to, $rp ) );
	}

	/** An open POS sale with one custom item (product 0) of 9.99 at $country, its pos_data reference set: order id, item id, net. */
	private function custom_sale( string $country ): array {
		$this->rates();
		$this->config( true );
		$net   = $this->net( $country, '9.99', 1 );
		$order = wc_create_order();
		$order->set_billing_country( $country );
		$order->set_shipping_country( $country );
		$order->set_created_via( 'woocommerce-pos' );
		$order->update_meta_data( '_woocommerce_pos_tax_based_on', 'billing' );
		$item = new \WC_Order_Item_Product();
		$item->set_name( 'Custom' );
		$item->set_quantity( 1 );
		$item->set_subtotal( $net );
		$item->set_total( $net );
		$item->add_meta_data( '_woocommerce_pos_data', $this->pos( '9.99', '9.99' ) );
		$order->add_item( $item );
		$order->calculate_totals();
		$order->set_status( 'pos-open' );
		$this->rec = wp_generate_uuid4();
		$order->update_meta_data( '_woocommerce_pos_uuid', $this->rec );
		$order->save();

		return array( $order->get_id(), $item->get_id(), $net );
	}

	/** The custom item at $q with $money, as the app pushes it. */
	private function custom_line( int $item_id, $q, $money ): array {
		return array(
			'id'         => $item_id,
			'product_id' => 0,
			'name'       => 'Custom',
			'quantity'   => $q,
			'subtotal'   => $money,
			'total'      => $money,
			'meta_data'  => array(
				array(
					'key'   => '_woocommerce_pos_data',
					'value' => $this->pos( '9.99', '9.99' ),
				),
			),
		);
	}

	/** A push of a quick discount of 10 percent, as the app writes its first push. */
	private function quick(): array {
		return array(
			'code'      => 'pos-discount',
			'meta_data' => array(
				array(
					'key'   => '_wcpos_quick_discount',
					'value' => array(
						'discount_type' => 'percent',
						'amount'        => '10',
					),
				),
			),
		);
	}

	public function test_r2f_new_return_line_on_a_create_at_the_honest_port_is_saved_negative(): void {
		// Arrange: a cashier holding PRICES only.
		$this->rates();
		$this->config( true );
		$this->deny( array( Selling_Guard::DISCOUNTS, Selling_Guard::TAXES ) );
		$product = $this->product( '9.99' );
		$net     = $this->net( 'DE', '9.99', -1 );
		$this->assertLessThan( 0, (float) $net, 'precondition: a negative port' );

		// Act.
		$response = $this->create( 'DE', array( $this->line( 0, $product, -1, $net ) ) );

		// Assert.
		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array(), $this->refused( $response ) );
		$this->assertSame( array( '-1', $this->decimal( $net ), $this->decimal( $net ) ), $this->money_of( $this->order_id( $response ) ) );
	}

	public function test_r2f_new_return_line_on_an_update_at_the_honest_port_is_saved_negative(): void {
		// Arrange: a cashier holding PRICES only, a sale of one line.
		$this->rates();
		$this->config( true );
		$this->deny( array( Selling_Guard::DISCOUNTS, Selling_Guard::TAXES ) );
		list( $order_id, $item_id, $product, $net ) = $this->born( 'DE', '9.99', 1 );
		$return                                     = $this->product( '9.99' );
		$money                                      = $this->net( 'DE', '9.99', -1 );

		// Act: the stored line kept, a q -1 line added.
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, 1, $net ), $this->line( 0, $return, -1, $money ) ), $this->billing( 'DE' ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array(), $this->refused( $response ) );
		$added = array_values( array_filter( $this->items( $order_id ), static fn( $item ) => $item->get_product_id() === $return->get_id() ) );
		$this->assertCount( 1, $added );
		$this->assertSame( array( '-1', $this->decimal( $money ), $this->decimal( $money ) ), array( $this->decimal( $added[0]->get_quantity() ), $this->decimal( $added[0]->get_subtotal() ), $this->decimal( $added[0]->get_total() ) ) );
	}

	public function test_r2f_new_return_line_cut_by_a_cent_is_put_back_to_the_signed_port(): void {
		// Arrange.
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		$product = $this->product( '9.99' );
		$port    = $this->net( 'DE', '9.99', -3 );

		// Act: q -3 at 0.01 below the honest value.
		$response = $this->create( 'DE', array( $this->line( 0, $product, -3, $this->six( (float) $port - 0.01 ) ) ) );

		// Assert: refused DISCOUNTS, put back to port( 9.99, -3 ), negative.
		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( Selling_Guard::DISCOUNTS ), $this->refused( $response ) );
		$this->assertSame( array( '-3', $this->decimal( $port ), $this->decimal( $port ) ), $this->money_of( $this->order_id( $response ) ) );
	}

	public function test_r2f_stored_return_line_repriced_by_a_prices_holder_at_the_port_is_accepted(): void {
		// Arrange: a return line at q -2; the cashier holds PRICES only.
		$this->rates();
		$this->config( true );
		list( $order_id, $item_id, $product ) = $this->born_return( 'DE', '9.99', -2 );
		$this->deny( array( Selling_Guard::DISCOUNTS, Selling_Guard::TAXES ) );
		$money = $this->net( 'DE', '10.99', -2 );

		// Act: pos_data price raised to 10.99, money at port( 10.99, -2 ).
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, -2, $money, '10.99' ) ), $this->billing( 'DE' ) );

		// Assert.
		$this->assert_saved( $response, $order_id, $money, 'q -2 at 10.99' );
	}

	public function test_r2f_moved_custom_line_missing_both_candidates_is_a_422(): void {
		// Arrange: a custom item born at FR, moved to DE; no custom-line or money permission.
		list( $order_id, $item_id, $net ) = $this->custom_sale( 'FR' );
		$this->deny( array_merge( self::MONEY, array( Selling_Guard::CUSTOM_LINES ) ) );
		$this->assert_saved( $this->push_rebased( $order_id, array( $this->custom_line( $item_id, 1, $net ) ), $this->billing( 'DE' ) ), $order_id, $net, 'move' );

		// Act: q 3 at 1.00.
		$response = $this->push( $order_id, array( $this->custom_line( $item_id, 3, '1.00' ) ), $this->billing( 'DE' ) );

		// Assert: a 422, the line as stored.
		$this->assert_422( $response, 'wcpos_line_net_changed', 'q 3 at 1.00' );
		$this->assertSame( array( '1', $this->decimal( $net ), $this->decimal( $net ) ), $this->money_of( $order_id ) );

		// Act and assert: q 2 at (i) is accepted.
		$first = $this->anchored( $net, 1, 2 );
		$this->assertSame( '18.672898', $first );
		$this->assert_saved( $this->push( $order_id, array( $this->custom_line( $item_id, 2, $first ) ), $this->billing( 'DE' ) ), $order_id, $first, 'q 2 at (i)' );
	}

	public function test_r2f_unmoved_custom_line_miss_is_put_back_to_the_open_candidate(): void {
		// Arrange: a custom item at FR throughout.
		list( $order_id, $item_id ) = $this->custom_sale( 'FR' );
		$this->deny( array_merge( self::MONEY, array( Selling_Guard::CUSTOM_LINES ) ) );

		// Act: q 1 to 3 at 1.00.
		$response = $this->push( $order_id, array( $this->custom_line( $item_id, 3, '1.00' ) ), $this->billing( 'FR' ) );

		// Assert: refused CUSTOM_LINES, put back to (ii) port( 9.99, 3 ) at FR.
		$this->assert_put_back( $response, $order_id, Selling_Guard::CUSTOM_LINES, $this->net( 'FR', '9.99', 3 ), 'q 3 at 1.00' );
		$this->assertSame( '3', $this->decimal( $this->item( $order_id )->get_quantity() ) );
	}

	public function test_r2f_push_at_the_anchored_candidate_failing_the_unit_check_with_the_open_one_is_put_back(): void {
		// Arrange: decimal quantities, P 8.69 born at FR.
		$this->decimal_qty();
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product, $net ) = $this->born( 'FR', '8.69', 1 );
		$first                                      = $this->anchored( $net, 1, 0.001 );
		$open                                       = $this->six( $this->net( 'FR', '8.69', 0.001 ) );
		$this->assertNotSame( $first, $open, 'precondition: (i) and (ii) differ' );
		$cap = (float) $first < (float) $open ? Selling_Guard::DISCOUNTS : Selling_Guard::PRICES;

		// Act: q 1 to 0.001 at (i).
		$response = $this->push_rebased( $order_id, array( $this->line( $item_id, $product, 0.001, $first ) ), $this->billing( 'FR' ) );

		// Assert: the direction only, put back to (ii).
		$this->assert_put_back( $response, $order_id, $cap, $open, 'q 0.001 at (i)' );
		$this->assertSame( '0.001', $this->decimal( $this->item( $order_id )->get_quantity() ) );

		// Act and assert: the same push at (ii) is accepted.
		list( $order_id, $item_id, $product ) = $this->born( 'FR', '8.69', 1 );
		$this->assert_saved( $this->push_rebased( $order_id, array( $this->line( $item_id, $product, 0.001, $open ) ), $this->billing( 'FR' ) ), $order_id, $open, 'q 0.001 at (ii)' );
	}

	public function test_r2f_coupon_entries_that_do_not_resolve_leave_the_total_judged(): void {
		// Arrange: no stored coupons; the cashier applies coupons but gives no discounts.
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		wp_get_current_user()->add_cap( Selling_Guard::COUPONS, true );
		$store_coupon = $this->coupon( 'r2fstore' );

		foreach ( array(
			'an unknown item id'                  => array(
				'id'   => 999999,
				'code' => null,
			),
			'a store coupon id, not a sale item' => array(
				'id'   => $store_coupon,
				'code' => null,
			),
		) as $label => $entry ) {
			list( $order_id, $item_id, $product, $net ) = $this->born( 'DE', '9.99', 1 );
			$line                                       = $this->line( $item_id, $product, 1, $net );
			$line['total']                              = '5.000000';
			$forward                                    = array(
				'line_items'   => array( $line ),
				'coupon_lines' => array( $entry ),
			);

			// Act: judge_prices() directly, then the push.
			$judged   = Selling_Guard::judge_prices( wc_get_order( $order_id ), $forward, false, $this->state( 'DE' ) );
			$response = $this->push( $order_id, array( $line ), array( 'coupon_lines' => array( $entry ) ) + $this->billing( 'DE' ) );

			// Assert: the total is judged, refused DISCOUNTS and put back.
			$this->assertSame( array( Selling_Guard::DISCOUNTS ), array_column( $judged['refused'], 'permission' ), $label );
			$this->assert_put_back( $response, $order_id, Selling_Guard::DISCOUNTS, $net, $label );
		}

		// Act: a code no store coupon has.
		list( $order_id, $item_id, $product, $net ) = $this->born( 'DE', '9.99', 1 );
		$line                                       = $this->line( $item_id, $product, 1, $net );
		$line['total']                              = '5.000000';
		$response                                   = $this->push( $order_id, array( $line ), array( 'coupon_lines' => array( array( 'code' => 'no-such-code' ) ) ) + $this->billing( 'DE' ) );

		// Assert: wc/v3 refuses the code; the total stays as stored.
		$this->assertSame( 400, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'woocommerce_rest_invalid_coupon', $response->get_data()['code'] ?? null );
		$this->assertSame( array( '1', $this->decimal( $net ), $this->decimal( $net ) ), $this->money_of( $order_id ) );
	}

	public function test_r2f_a_store_coupon_added_by_code_is_recalculated_by_woocommerce(): void {
		// Arrange.
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		wp_get_current_user()->add_cap( Selling_Guard::COUPONS, true );
		$this->coupon( 'r2fbycode' );
		list( $order_id, $item_id, $product, $net ) = $this->born( 'DE', '9.99', 1 );
		$line                                       = $this->line( $item_id, $product, 1, $net );
		$line['total']                              = '1.000000';

		// Act.
		$response = $this->push( $order_id, array( $line ), array( 'coupon_lines' => array( array( 'code' => 'r2fbycode' ) ) ) + $this->billing( 'DE' ) );

		// Assert: accepted; the saved total is WooCommerce's own, not the pushed 1.000000.
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array(), $this->refused( $response ) );
		$this->assertCount( 1, wc_get_order( $order_id )->get_coupons() );
		list( , $subtotal, $total ) = $this->money_of( $order_id );
		$this->assertSame( $this->decimal( $net ), $subtotal );
		$this->assertNotSame( '1', $total );
		$order = wc_get_order( $order_id );
		$order->recalculate_coupons();
		$this->assertSame( $total, $this->money_of( $order_id )[2], 'saved as WooCommerce recalculates it' );
	}

	public function test_r2f_stored_coupon_without_coupon_lines_cut_total_is_put_back(): void {
		// Arrange.
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		$this->coupon( 'r2fcut' );
		list( $order_id, $item_id, $product, $net, $total ) = $this->coupon_sale( 'DE', '9.99', 1, 'r2fcut' );
		$line                                               = $this->line( $item_id, $product, 1, $net );
		$line['total']                                      = $this->six( (float) $total - 1 );

		// Act.
		$response = $this->push( $order_id, array( $line ), $this->billing( 'DE' ) );

		// Assert: refused DISCOUNTS, the stored total kept.
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( Selling_Guard::DISCOUNTS ), $this->refused( $response ) );
		$this->assertSame( array( '1', $this->decimal( $net ), $this->decimal( $total ) ), $this->money_of( $order_id ) );
	}

	public function test_r2f_an_unknown_coupon_id_never_saves_the_cut_total(): void {
		// Arrange: a fresh sale; the cashier applies coupons but gives no discounts.
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		wp_get_current_user()->add_cap( Selling_Guard::COUPONS, true );
		list( $order_id, $item_id, $product, $net ) = $this->born( 'DE', '9.99', 1 );
		$line                                       = $this->line( $item_id, $product, 1, $net );
		$line['total']                              = '5.000000';

		// Act.
		$response = $this->push( $order_id, array( $line ), array( 'coupon_lines' => array( array( 'id' => 999999 ) ) ) + $this->billing( 'DE' ) );

		// Assert: wc/v3 answers 400; whatever it answers, the stored total is unchanged.
		$this->assertSame( 400, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( '1', $this->decimal( $net ), $this->decimal( $net ) ), $this->money_of( $order_id ) );
	}

	public function test_r2f_removing_the_stored_coupon_by_id_is_recalculated_by_woocommerce(): void {
		// Arrange.
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		$this->coupon( 'r2fremove' );
		list( $order_id, $item_id, $product, $net ) = $this->coupon_sale( 'DE', '9.99', 1, 'r2fremove' );
		$entry                                      = array(
			'id'   => $this->coupon_item_id( $order_id ),
			'code' => null,
		);

		// Act: the app's removal shape, every total re-priced up to its subtotal.
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, 1, $net ) ), array( 'coupon_lines' => array( $entry ) ) + $this->billing( 'DE' ) );

		// Assert: accepted, the coupon gone, the line undiscounted.
		$this->assert_saved( $response, $order_id, $net, 'removal' );
		$this->assertSame( array(), wc_get_order( $order_id )->get_coupons() );
	}

	public function test_r2f_quick_discount_first_push_needs_discounts(): void {
		// Arrange: a DISCOUNTS holder.
		$this->rates();
		$this->config( true );
		$this->deny( array( Selling_Guard::PRICES, Selling_Guard::TAXES ) );
		list( $order_id, $item_id, $product, $net ) = $this->born( 'DE', '9.99', 1 );
		$line                                       = $this->line( $item_id, $product, 1, $net );
		$line['total']                              = $this->six( (float) $net * 0.9 );

		// Act and assert: accepted, the quick discount stored.
		$response = $this->push( $order_id, array( $line ), array( 'coupon_lines' => array( $this->quick() ) ) + $this->billing( 'DE' ) );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array(), $this->refused( $response ) );
		$this->assertCount( 1, wc_get_order( $order_id )->get_coupons() );

		// Arrange: a cashier without DISCOUNTS.
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product, $net ) = $this->born( 'DE', '9.99', 1 );
		$line                                       = $this->line( $item_id, $product, 1, $net );
		$line['total']                              = $this->six( (float) $net * 0.9 );
		$forward                                    = array(
			'line_items'   => array( $line ),
			'coupon_lines' => array( $this->quick() ),
		);

		// Act: judge_prices() on the raw forward, the quick discount still in it.
		$judged = Selling_Guard::judge_prices( wc_get_order( $order_id ), $forward, false, $this->state( 'DE' ) );

		// Assert: the quick discount does not resolve, so the total is judged: refused DISCOUNTS, put back.
		$this->assertSame( array( Selling_Guard::DISCOUNTS ), array_column( $judged['refused'], 'permission' ) );
		$this->assertSame( (string) $this->item( $order_id )->get_total(), $judged['forward']['line_items'][0]['total'] );

		// Act: the same push.
		$response = $this->push( $order_id, array( $line ), array( 'coupon_lines' => array( $this->quick() ) ) + $this->billing( 'DE' ) );

		// Assert: refused DISCOUNTS; no coupon, the line undiscounted.
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( Selling_Guard::DISCOUNTS ), $this->refused( $response ) );
		$this->assertSame( array(), wc_get_order( $order_id )->get_coupons() );
		$this->assertSame( array( '1', $this->decimal( $net ), $this->decimal( $net ) ), $this->money_of( $order_id ) );
	}

	/** @dataProvider provide_unit */
	public function test_r2f_a_total_one_unit_off_on_an_unchanged_couponed_line_is_kept_as_stored( int $dp, float $unit ): void {
		// Arrange.
		$this->rates();
		$this->config( true, $dp );
		$this->deny( self::MONEY );
		$this->coupon( 'r2fpenny' );
		foreach ( array( 1, -1 ) as $sign ) {
			list( $order_id, $item_id, $product, $net, $total ) = $this->coupon_sale( 'DE', '9.99', 1, 'r2fpenny' );
			$line                                               = $this->line( $item_id, $product, 1, $net );
			$line['total']                                      = $this->six( (float) $total + $sign * $unit );

			// Act: judge_prices() directly, then the push.
			$judged   = Selling_Guard::judge_prices( wc_get_order( $order_id ), array( 'line_items' => array( $line ) ), false, $this->state( 'DE' ) );
			$response = $this->push( $order_id, array( $line ), $this->billing( 'DE' ) );

			// Assert: nothing refused; the forward's total is rewritten to the stored string, and that is what is saved.
			$this->assertSame( array(), $judged['refused'], (string) $sign );
			$this->assertSame( $total, $judged['forward']['line_items'][0]['total'], (string) $sign );
			$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
			$this->assertSame( array(), $this->refused( $response ), (string) $sign );
			$this->assertSame( $total, (string) $this->item( $order_id )->get_total(), (string) $sign );
		}
	}

	public function provide_unit(): array {
		return array(
			'dp 2, 0.01'  => array( 2, 0.01 ),
			'dp 3, 0.001' => array( 3, 0.001 ),
		);
	}

	public function test_r2f_a_total_two_units_off_on_an_unchanged_couponed_line_is_put_back(): void {
		// Arrange.
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		$this->coupon( 'r2ftwo' );
		foreach ( array(
			Selling_Guard::DISCOUNTS => -0.02,
			Selling_Guard::PRICES    => 0.02,
		) as $cap => $off ) {
			list( $order_id, $item_id, $product, $net, $total ) = $this->coupon_sale( 'DE', '9.99', 1, 'r2ftwo' );
			$line                                               = $this->line( $item_id, $product, 1, $net );
			$line['total']                                      = $this->six( (float) $total + $off );

			// Act.
			$response = $this->push( $order_id, array( $line ), $this->billing( 'DE' ) );

			// Assert: refused the direction, the stored total kept.
			$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
			$this->assertSame( array( $cap ), $this->refused( $response ) );
			$this->assertSame( array( '1', $this->decimal( $net ), $this->decimal( $total ) ), $this->money_of( $order_id ) );
		}
	}

	/**
	 * The one-unit tolerance holds only at an unchanged quantity. q 1 to 2 with the total at (i) + 0.01 is judged by the
	 * standing rule: the stored total is discounted, so (ii) is closed for it, and a miss of (i) on an anchored line is a
	 * `w1`: a 422, the line as stored. At q 1 to 1.001, where (i) is within one unit of the stored total, (i) is accepted.
	 */
	public function test_r2f_a_total_one_unit_off_with_a_quantity_change_is_judged_by_the_standing_rule(): void {
		// Arrange.
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		$this->coupon( 'r2fqty' );
		list( $order_id, $item_id, $product, $net, $total ) = $this->coupon_sale( 'DE', '9.99', 1, 'r2fqty' );
		$line                                               = $this->line( $item_id, $product, 2, $this->net( 'DE', '9.99', 2 ) );
		$line['total']                                      = $this->six( (float) $this->anchored( $total, 1, 2 ) + 0.01 );

		// Act.
		$response = $this->push( $order_id, array( $line ), $this->billing( 'DE' ) );

		// Assert: a 422, the line as stored.
		$this->assert_422( $response, 'wcpos_line_net_changed', 'q 2, total (i) + 0.01' );
		$this->assertSame( array( '1', $this->decimal( $net ), $this->decimal( $total ) ), $this->money_of( $order_id ) );

		// Arrange: decimal quantities, q 1 to 1.001, the total at (i), within one unit of the stored total.
		$this->decimal_qty();
		list( $order_id, $item_id, $product, $net, $total ) = $this->coupon_sale( 'DE', '9.99', 1, 'r2fqty' );
		$line                                               = $this->line( $item_id, $product, 1.001, $this->net( 'DE', '9.99', 1.001 ) );
		$line['total']                                      = $this->anchored( $total, 1, 1.001 );
		$this->assertLessThanOrEqual( 0.01, abs( (float) $line['total'] - (float) $total ), 'precondition: within one unit of the stored total' );

		// Act.
		$response = $this->push_rebased( $order_id, array( $line ), $this->billing( 'DE' ) );

		// Assert: accepted at the new quantity.
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array(), $this->refused( $response ) );
		$this->assertSame( '1.001', $this->decimal( $this->item( $order_id )->get_quantity() ) );
	}

	/** coupon_lines carrying the stored coupon by id resolve: subtotal-only mode, the total is not judged. */
	public function test_r2f_a_total_one_unit_off_with_the_stored_coupon_in_coupon_lines_is_not_judged(): void {
		// Arrange.
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		$this->coupon( 'r2fcarried' );
		list( $order_id, $item_id, $product, $net, $total ) = $this->coupon_sale( 'DE', '9.99', 1, 'r2fcarried' );
		$line                                               = $this->line( $item_id, $product, 1, $net );
		$line['total']                                      = $this->six( (float) $total + 0.01 );
		$entry                                              = array(
			'id'   => $this->coupon_item_id( $order_id ),
			'code' => 'r2fcarried',
		);

		// Act: judge_prices() directly, then the push.
		$forward  = array(
			'line_items'   => array( $line ),
			'coupon_lines' => array( $entry ),
		);
		$judged   = Selling_Guard::judge_prices( wc_get_order( $order_id ), $forward, false, $this->state( 'DE' ) );
		$response = $this->push( $order_id, array( $line ), array( 'coupon_lines' => array( $entry ) ) + $this->billing( 'DE' ) );

		// Assert: the total is not judged and goes forward as pushed; WooCommerce then re-applies the coupon, so the saved total is its own.
		$this->assertSame( array(), $judged['refused'] );
		$this->assertSame( $line['total'], $judged['forward']['line_items'][0]['total'] );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array(), $this->refused( $response ) );
		$this->assertSame( array( '1', $this->decimal( $net ), $this->decimal( $total ) ), $this->money_of( $order_id ) );
	}

	public function test_r2f_couponed_requantify_with_the_total_equal_to_a_passing_subtotal_is_accepted(): void {
		// Arrange.
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		$this->coupon( 'r2fequal' );
		list( $order_id, $item_id, $product ) = $this->coupon_sale( 'DE', '9.99', 1, 'r2fequal' );
		$port                                 = $this->net( 'DE', '9.99', 2 );

		// Act: q 1 to 2, subtotal = total = (ii).
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, 2, $port ) ), $this->billing( 'DE' ) );

		// Assert: accepted; the subtotal as pushed, the total as WooCommerce re-applies the coupon to it.
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array(), $this->refused( $response ) );
		list( $q, $subtotal, $total ) = $this->money_of( $order_id );
		$this->assertSame( array( '2', $this->decimal( $port ) ), array( $q, $subtotal ) );
		$order = wc_get_order( $order_id );
		$order->recalculate_coupons();
		$this->assertSame( $total, $this->money_of( $order_id )[2] );
	}

	/**
	 * The total-equals-subtotal rule has no tolerance: a total one unit below the subtotal is judged by the standing rule.
	 * Its (i) is the discounted stored unit × 2, which it is above, on an anchored line: a PRICES `w1`, a 422.
	 */
	public function test_r2f_couponed_requantify_with_the_total_a_unit_below_the_subtotal_is_judged(): void {
		// Arrange.
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		$this->coupon( 'r2fbelow' );
		list( $order_id, $item_id, $product, $net, $total ) = $this->coupon_sale( 'DE', '9.99', 1, 'r2fbelow' );
		$line                                               = $this->line( $item_id, $product, 2, $this->net( 'DE', '9.99', 2 ) );
		$line['total']                                      = $this->six( (float) $line['subtotal'] - 0.01 );

		// Act.
		$response = $this->push( $order_id, array( $line ), $this->billing( 'DE' ) );

		// Assert: a 422, the line as stored.
		$this->assert_422( $response, 'wcpos_line_net_changed', 'total a unit below' );
		$this->assertSame( array( '1', $this->decimal( $net ), $this->decimal( $total ) ), $this->money_of( $order_id ) );
	}

	/**
	 * A failing subtotal leaves the total judged: the subtotal 0.01 below (ii) is a DISCOUNTS miss, and the total equal to
	 * it is above its (i), the discounted stored unit × 2, on an anchored line: a PRICES `w1`, so the push is a 422.
	 */
	public function test_r2f_couponed_requantify_with_a_failing_subtotal_does_not_exempt_the_total(): void {
		// Arrange.
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		$this->coupon( 'r2ffail' );
		list( $order_id, $item_id, $product, $net, $total ) = $this->coupon_sale( 'DE', '9.99', 1, 'r2ffail' );
		$money                                              = $this->six( (float) $this->net( 'DE', '9.99', 2 ) - 0.01 );

		// Act.
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, 2, $money ) ), $this->billing( 'DE' ) );

		// Assert: refused, the line as stored.
		$this->assert_422( $response, 'wcpos_line_net_changed', 'subtotal a unit below' );
		$this->assertSame( array( '1', $this->decimal( $net ), $this->decimal( $total ) ), $this->money_of( $order_id ) );
	}

	public function test_r2f_retaxed_couponed_line_at_the_apps_anchor_is_accepted(): void {
		// Arrange: born at FR with a stored coupon, moved to DE.
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		$this->coupon( 'r2fanchor' );
		list( $order_id, $item_id, $product, $net, $total ) = $this->coupon_sale( 'FR', '9.99', 1, 'r2fanchor' );
		$line                                               = $this->line( $item_id, $product, 1, $net );
		$line['total']                                      = $total;
		$response                                           = $this->push_rebased( $order_id, array( $line ), $this->billing( 'DE' ) );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array(), $this->refused( $response ), 'move' );
		$this->assertNotSame( $this->six( $net ), $this->six( $this->net( 'DE', '9.99', 1 ) ), 'precondition: (ii) closed' );
		$total = (string) $this->item( $order_id )->get_total();
		$line  = $this->line( $item_id, $product, 2, $this->anchored( $net, 1, 2 ) );

		// Act: q 1 to 2, subtotal (i), total the app's anchorTo r( r( S_total / 1 ) × 2 ).
		$line['total'] = $this->anchored( $total, 1, 2 );
		$response      = $this->push( $order_id, array( $line ), $this->billing( 'DE' ) );

		// Assert: accepted; the subtotal as pushed, the total as WooCommerce re-applies the coupon to it.
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array(), $this->refused( $response ) );
		list( $q, $subtotal, $saved ) = $this->money_of( $order_id );
		$this->assertSame( array( '2', $this->decimal( $line['subtotal'] ) ), array( $q, $subtotal ) );
		$order = wc_get_order( $order_id );
		$order->recalculate_coupons();
		$this->assertSame( $saved, $this->money_of( $order_id )[2] );
	}

	public function test_r2f_cashier_with_prices_and_discounts_is_untouched_by_the_coupon_rules(): void {
		// Arrange: only TAXES denied; coupons allowed.
		$this->rates();
		$this->config( true );
		$this->deny( array( Selling_Guard::TAXES ) );
		wp_get_current_user()->add_cap( Selling_Guard::COUPONS, true );
		$this->coupon( 'r2fholder' );

		// Act and assert: an unknown coupon id with the total cut to 5.000000 (row 8), saved as pushed.
		list( $order_id, $item_id, $product, $net ) = $this->born( 'DE', '9.99', 1 );
		$line                                       = $this->line( $item_id, $product, 1, $net );
		$line['total']                              = '5.000000';
		$response                                   = $this->push(
			$order_id,
			array( $line ),
			array(
				'coupon_lines' => array(
					array(
						'id'   => 999999,
						'code' => null,
					),
				),
			) + $this->billing( 'DE' )
		);
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array(), $this->refused( $response ) );
		$this->assertSame( array( '1', $this->decimal( $net ), '5' ), $this->money_of( $order_id ) );

		// Act and assert: a stored coupon, no coupon_lines, the total cut by 1.00 (row 10) or 0.02 either way (row 15).
		foreach ( array( -1, -0.02, 0.02 ) as $off ) {
			list( $order_id, $item_id, $product, $net, $total ) = $this->coupon_sale( 'DE', '9.99', 1, 'r2fholder' );
			$line                                               = $this->line( $item_id, $product, 1, $net );
			$line['total']                                      = $this->six( (float) $total + $off );
			$response                                           = $this->push( $order_id, array( $line ), $this->billing( 'DE' ) );
			$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
			$this->assertSame( array(), $this->refused( $response ), (string) $off );
			// WooCommerce re-applies the stored coupon after the write, so the saved total is its own.
			$this->assertSame( array( '1', $this->decimal( $net ), $this->decimal( $total ) ), $this->money_of( $order_id ), (string) $off );
		}

		// Act and assert: q 1 to 2 with subtotal = total 0.01 below (ii) (row 20).
		list( $order_id, $item_id, $product ) = $this->coupon_sale( 'DE', '9.99', 1, 'r2fholder' );
		$money                                = $this->six( (float) $this->net( 'DE', '9.99', 2 ) - 0.01 );
		$response                             = $this->push( $order_id, array( $this->line( $item_id, $product, 2, $money ) ), $this->billing( 'DE' ) );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array(), $this->refused( $response ) );
		$this->assertSame( array( '2', $this->decimal( $money ) ), array_slice( $this->money_of( $order_id ), 0, 2 ) );
	}

	public function test_r2f_integer_0_with_money_under_decimal_quantities_is_a_422(): void {
		// Arrange.
		$this->decimal_qty();
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product, $net ) = $this->born( 'DE', '9.99', 3 );

		// Act: quantity int 0 at 99.99.
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, 0, '99.99' ) ), $this->billing( 'DE' ) );

		// Assert: a 422, the line as stored.
		$this->assert_422( $response, 'wcpos_line_net_changed', 'int 0 at 99.99' );
		$this->assertSame( array( '3', $this->decimal( $net ), $this->decimal( $net ) ), $this->money_of( $order_id ) );
	}

	public function test_r2f_integer_0_at_no_money_under_decimal_quantities_keeps_the_line_at_0(): void {
		// Arrange.
		$this->decimal_qty();
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product ) = $this->born( 'DE', '9.99', 3 );

		// Act: quantity int 0 at 0/0.
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, 0, '0' ) ), $this->billing( 'DE' ) );

		// Assert: kept at q 0, no money.
		$this->assert_saved( $response, $order_id, '0', 'int 0 at 0' );
		$this->assertSame( '0', $this->decimal( $this->item( $order_id )->get_quantity() ) );
	}

	public function test_r2f_integer_0_without_decimal_quantities_removes_the_line(): void {
		// Arrange.
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product ) = $this->born( 'DE', '9.99', 3 );

		// Act: quantity int 0 at 99.99.
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, 0, '99.99' ) ), $this->billing( 'DE' ) );

		// Assert: WooCommerce's removal.
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array(), $this->refused( $response ) );
		$this->assertSame( array(), $this->items( $order_id ) );
	}

	public function test_r2f_new_line_at_integer_0_with_money_under_decimal_quantities_is_refused(): void {
		// Arrange.
		$this->decimal_qty();
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		$product = $this->product( '9.99' );

		// Act: a new line at quantity int 0 and 99.99.
		$response = $this->create( 'DE', array( $this->line( 0, $product, 0, '99.99' ) ) );

		// Assert: refused PRICES; no line carries 99.99.
		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( Selling_Guard::PRICES ), $this->refused( $response ) );
		foreach ( $this->items( $this->order_id( $response ) ) as $item ) {
			$this->assertNotSame( '99.99', $this->decimal( $item->get_subtotal() ) );
			$this->assertNotSame( '99.99', $this->decimal( $item->get_total() ) );
		}
	}

	// ---- Acceptance 5: money inputs are plain decimals. ----

	private static function call( string $method, ...$args ) {
		$reflection = new \ReflectionMethod( Selling_Guard::class, $method );
		wcpos_tests_reflection_access( $reflection );

		return $reflection->invoke( null, ...$args );
	}

	/** A forward with one product line whose $field (pos_data price or regular_price, or quantity) is $value. */
	private function forward_with( string $field, $value ): array {
		$line = array(
			'product_id' => 1,
			'quantity'   => 1,
			'subtotal'   => '10',
			'total'      => '10',
		);
		if ( 'quantity' === $field ) {
			$line['quantity'] = $value;
		} else {
			$line['meta_data'] = array(
				array(
					'key'   => '_woocommerce_pos_data',
					'value' => array( $field => $value ),
				),
			);
		}

		return array( 'line_items' => array( $line ) );
	}

	/**
	 * @dataProvider provide_canonical_vectors
	 */
	public function test_money_input_canonical_vectors( $value, ?string $expected, ?string $signed = null ): void {
		foreach ( array( 'price', 'regular_price', 'quantity' ) as $field ) {
			// Act: a line's quantity is signed (a return line), its pos_data price and regular price are not.
			$want    = 'quantity' === $field ? $signed ?? $expected : $expected;
			$plain   = self::call( 'plain', $value, true, 'quantity' === $field );
			$invalid = self::call( 'invalid_money', $this->forward_with( $field, $value ) );

			// Assert.
			$this->assertSame( $want, $plain, $field );
			if ( null === $want ) {
				$this->assertInstanceOf( \WP_Error::class, $invalid, $field );
				$this->assertSame( 'wcpos_invalid_money', $invalid->get_error_code() );
				$this->assertSame( array( 'status' => 422 ), $invalid->get_error_data() );
				$this->assertStringContainsString( $field, $invalid->get_error_message() );
			} else {
				$this->assertNull( $invalid, $field );
			}
		}
	}

	public function provide_canonical_vectors(): array {
		return array(
			'int 0'            => array( 0, '0' ),
			'int 10'           => array( 10, '10' ),
			'int 100'          => array( 100, '100' ),
			'float 0.0'        => array( 0.0, '0' ),
			'float 10.0'       => array( 10.0, '10' ),
			'float 100.0'      => array( 100.0, '100' ),
			'float 0.5'        => array( 0.5, '0.5' ),
			'float 9.99'       => array( 9.99, '9.99' ),
			'float 9.99 + ulp' => array( 9.990000000000002, '9.99' ),
			'float 1e-7'       => array( 1e-7, '0.0000001' ),
			'float 1e-11'      => array( 1e-11, '0' ),
			'float 1e21'       => array( 1e21, '1000000000000000000000' ),
			'float -0.0'       => array( -0.0, '0' ),
			'float -1.0'       => array( -1.0, null, '-1' ),
			'float -1.5'       => array( -1.5, null, '-1.5' ),
			'float -0.01'      => array( -0.01, null, '-0.01' ),
			'float -1e-11'     => array( -1e-11, null, '0' ),
			'int -1'           => array( -1, null, '-1' ),
			'string -2'        => array( '-2', null, '-2' ),
			'NAN'              => array( NAN, null ),
			'INF'              => array( INF, null ),
			'-INF'             => array( -INF, null ),
			'true'             => array( true, null ),
			'false'            => array( false, null ),
			'string 9.99'      => array( '9.99', '9.99' ),
			'string 1e1'       => array( '1e1', null ),
			'string space 5'   => array( ' 5', null ),
			'string +5'        => array( '+5', null ),
			'string 5.'        => array( '5.', null ),
			'string .5'        => array( '.5', null ),
			'string empty'     => array( '', null ),
			'null'             => array( null, null ),
			'array'            => array( array( 1 ), null ),
		);
	}

	/**
	 * @dataProvider provide_rejected_subtotals
	 */
	public function test_rejected_line_subtotal_is_a_422_naming_the_field_for_an_admin( $money ): void {
		// Arrange: every permission held.
		list( $order_id, $item_id, $product ) = $this->eleven();
		$this->deny( array() );

		// Act.
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, 1, $money ) ) );

		// Assert.
		$this->assert_422( $response, 'wcpos_invalid_money', (string) wp_json_encode( $money ) );
		$this->assertStringContainsString( 'line_items[0].subtotal', $response->get_data()['message'] );
		$this->assertSame( '9.166667', $this->decimal( $this->item( $order_id )->get_subtotal() ) );
	}

	public function provide_rejected_subtotals(): array {
		return array(
			'abc'        => array( 'abc' ),
			'1e1'        => array( '1e1' ),
			'space 5'    => array( ' 5' ),
			'+5'         => array( '+5' ),
			'5.'         => array( '5.' ),
			'.5'         => array( '.5' ),
			'empty'      => array( '' ),
			'float 9.99' => array( 9.99 ),
			'true'       => array( true ),
			'null'       => array( null ),
		);
	}

	/**
	 * @dataProvider provide_accepted_subtotals
	 */
	public function test_int_and_plain_string_subtotal_pass( $money, string $stored ): void {
		// Arrange: an excl store, where the money is the price.
		$this->rates();
		$this->config( false );
		list( $order_id, $item_id, $product ) = $this->born( $this->base, '11', 1 );
		$this->deny( array() );

		// Act.
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, 1, $money ) ) );

		// Assert.
		$this->assert_saved( $response, $order_id, $stored, (string) wp_json_encode( $money ) );
	}

	public function provide_accepted_subtotals(): array {
		return array(
			'string 11.00' => array( '11.00', '11' ),
			'string -11.00 (signed)' => array( '-11.00', '-11' ),
		);
	}

	/** WooCommerce's REST schema types a line subtotal as a string, so an int never reaches the guard over REST. */
	public function test_int_subtotal_and_total_pass_the_money_check(): void {
		// Arrange.
		$forward = array(
			'line_items'    => array(
				array(
					'product_id' => 1,
					'quantity'   => 1,
					'subtotal'   => 11,
					'total'      => 0,
				),
			),
			'fee_lines'     => array( array( 'total' => -5 ) ),
			'shipping_lines' => array( array( 'total' => 3 ) ),
		);

		// Act.
		$invalid = self::call( 'invalid_money', $forward );

		// Assert.
		$this->assertNull( $invalid );
	}

	/**
	 * @dataProvider provide_float_prices
	 */
	public function test_float_pos_data_price_reads_as_its_plain_decimal( float $price, string $catalogue ): void {
		// Arrange: no PRICES; a price that reads as the catalogue price is no change.
		$this->rates();
		$this->config( true );
		$this->deny( self::MONEY );
		list( $order_id, $item_id, $product ) = $this->born( 'DE', $catalogue, 1 );
		$money                                = $this->net( 'DE', $catalogue, 2 );

		// Act.
		$response = $this->push( $order_id, array( $this->line( $item_id, $product, 2, $money, $price ) ) );

		// Assert.
		$this->assert_saved( $response, $order_id, $money, (string) $price );
	}

	public function provide_float_prices(): array {
		return array(
			'9.990000000000002' => array( 9.990000000000002, '9.99' ),
			'10.0'              => array( 10.0, '10' ),
		);
	}

	/**
	 * @dataProvider provide_bad_float_prices
	 */
	public function test_nan_inf_and_negative_price_are_a_422( float $price ): void {
		// Arrange: JSON cannot carry NAN or INF, so the decoded forward is judged directly.
		$forward = $this->forward_with( 'price', $price );

		// Act.
		$judged = Selling_Guard::judge( null, $forward, false );

		// Assert.
		$this->assertInstanceOf( \WP_Error::class, $judged );
		$this->assertSame( 'wcpos_invalid_money', $judged->get_error_code() );
		$this->assertStringContainsString( 'line_items[0]._woocommerce_pos_data.price', $judged->get_error_message() );
	}

	public function provide_bad_float_prices(): array {
		return array(
			'NAN'  => array( NAN ),
			'INF'  => array( INF ),
			'-1.0' => array( -1.0 ),
		);
	}

	public function test_float_line_subtotal_on_a_new_line_is_a_422(): void {
		// Arrange.
		$this->rates();
		$this->config( false );
		$this->deny( array() );

		// Act.
		$response = $this->create( $this->base, array( $this->line( 0, $this->product( '11' ), 1, 11.5 ) ) );

		// Assert.
		$this->assert_422( $response, 'wcpos_invalid_money', 'float subtotal' );
		$this->assertStringContainsString( 'line_items[0].subtotal', $response->get_data()['message'] );
	}

	// ---- Round 2g: an omitted quantity on a stored line is judged at the stored quantity (H1). ----

	/**
	 * A stored DE line of 9.99 (prices include tax unless 'excl') pushed with the money of one unit at a pos_data price of
	 * 9.99000001 (9.99 for 'no nudge') and its quantity omitted (kept for the '… present' shapes), every money permission
	 * and CUSTOM_LINES denied. Returns the response and the order id.
	 */
	private function r2g_push( string $shape ): array {
		$price = 'no nudge' === $shape ? '9.99' : '9.99000001';
		if ( 0 === strpos( $shape, 'custom' ) ) {
			list( $order_id, $item_id ) = $this->custom_sale( 'DE' );
			$item                       = $this->item( $order_id );
			$item->set_quantity( 3 );
			$item->set_subtotal( '25.184874' );
			$item->set_total( '25.184874' );
			$item->save();
			$order = wc_get_order( $order_id );
			$order->calculate_totals();
			$order->save();
			$line                          = $this->custom_line( $item_id, 3, $this->net( 'DE', $price, 1 ) );
			$line['meta_data'][0]['value'] = $this->pos( $price, '9.99' );
		} else {
			if ( 'decimal' === $shape ) {
				$this->decimal_qty();
			}
			$this->rates();
			$this->config( 'excl' !== $shape );
			$q = array(
				'return'  => -3,
				'decimal' => 2.5,
			)[ $shape ] ?? 3;
			if ( 'coupon' === $shape ) {
				$this->coupon( 'r2g' );
				list( $order_id, $item_id, $product ) = $this->coupon_sale( 'DE', '9.99', $q, 'r2g' );
			} else {
				list( $order_id, $item_id, $product ) = 'return' === $shape ? $this->born_return( 'DE', '9.99', $q ) : $this->born( 'DE', '9.99', $q );
			}
			$line = $this->line( $item_id, $product, $q, $this->net( 'DE', $price, 1 ), $price );
		}
		if ( false === strpos( $shape, 'present' ) ) {
			unset( $line['quantity'] );
		}
		$this->deny( array_merge( self::MONEY, array( Selling_Guard::CUSTOM_LINES ) ) );

		return array( $this->push_rebased( $order_id, array( $line ), $this->billing( 'DE' ) ), $order_id );
	}

	/**
	 * @dataProvider provide_r2g_one_unit_money
	 */
	public function test_r2g_one_unit_money_on_a_stored_line_is_refused_and_the_line_kept( string $shape, string $permission, array $kept ): void {
		// Arrange and act.
		list( $response, $order_id ) = $this->r2g_push( $shape );

		// Assert.
		$this->assertSame( 200, $response->get_status(), $shape . ' ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $permission ), $this->refused( $response ), $shape );
		$this->assertSame( $kept, $this->money_of( $order_id ), $shape );
	}

	public function provide_r2g_one_unit_money(): array {
		$kept = array( '3', '25.184874', '25.184874' );

		return array(
			'H1 incl, quantity omitted'               => array( 'incl', Selling_Guard::DISCOUNTS, $kept ),
			'H1 excl, quantity omitted'               => array( 'excl', Selling_Guard::DISCOUNTS, array( '3', '29.97', '29.97' ) ),
			'H1 return line q -3, quantity omitted'   => array( 'return', Selling_Guard::PRICES, array( '-3', '-25.184874', '-25.184874' ) ),
			'H1 decimal q 2.5, quantity omitted'      => array( 'decimal', Selling_Guard::DISCOUNTS, array( '2.5', '20.987395', '20.987395' ) ),
			'H1 couponed sale, quantity omitted'      => array( 'coupon', Selling_Guard::DISCOUNTS, array( '3', '25.184874', '22.663866' ) ),
			'H1 custom line, quantity omitted'        => array( 'custom', Selling_Guard::CUSTOM_LINES, $kept ),
			'control: custom line, quantity present'  => array( 'custom present', Selling_Guard::CUSTOM_LINES, $kept ),
			'control: no nudge, quantity omitted'     => array( 'no nudge', Selling_Guard::DISCOUNTS, $kept ),
			'control: nudge, quantity present'        => array( 'quantity present', Selling_Guard::DISCOUNTS, $kept ),
		);
	}

	public function test_r2g_prices_holder_raise_with_one_unit_money_and_quantity_omitted_is_not_saved_at_one_unit(): void {
		// Arrange: a cashier holding PRICES only raises the price to 10.99 with the money of one unit.
		$this->rates();
		$this->config( true );
		$this->deny( array( Selling_Guard::DISCOUNTS, Selling_Guard::TAXES ) );
		list( $order_id, $item_id, $product ) = $this->born( 'DE', '9.99', 3 );
		$one                                  = $this->net( 'DE', '10.99', 1 );
		$line                                 = $this->line( $item_id, $product, 3, $one, '10.99' );
		unset( $line['quantity'] );

		// Act.
		$response = $this->push( $order_id, array( $line ), $this->billing( 'DE' ) );

		// Assert: judged at port(10.99, 3), so the money of one unit is a discount, refused, and the stored money kept.
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( Selling_Guard::DISCOUNTS ), $this->refused( $response ) );
		$this->assertSame( array( '3', '25.184874', '25.184874' ), $this->money_of( $order_id ) );
		$this->assertNotSame( $this->decimal( $one ), $this->money_of( $order_id )[1], 'not the money of one unit' );
	}

	public function test_r2g_sub_minor_nudge_with_three_unit_money_and_quantity_omitted_is_saved(): void {
		// Arrange.
		$this->rates();
		$this->config( true );
		$this->deny( array_merge( self::MONEY, array( Selling_Guard::CUSTOM_LINES ) ) );
		list( $order_id, $item_id, $product ) = $this->born( 'DE', '9.99', 3 );
		$three                                = $this->net( 'DE', '9.99000001', 3 );
		$line                                 = $this->line( $item_id, $product, 3, $three, '9.99000001' );
		unset( $line['quantity'] );

		// Act.
		$response = $this->push( $order_id, array( $line ), $this->billing( 'DE' ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array(), $this->refused( $response ) );
		$this->assertSame( array( '3', $this->decimal( $three ), $this->decimal( $three ) ), $this->money_of( $order_id ) );
	}

	public function test_r2g_null_quantity_on_a_stored_line_is_a_422(): void {
		// Arrange.
		$this->rates();
		$this->config( true );
		$this->deny( array_merge( self::MONEY, array( Selling_Guard::CUSTOM_LINES ) ) );
		list( $order_id, $item_id, $product ) = $this->born( 'DE', '9.99', 3 );
		$line                                 = $this->line( $item_id, $product, 3, $this->net( 'DE', '9.99000001', 1 ), '9.99000001' );
		$line['quantity']                     = null;

		// Act.
		$response = $this->push( $order_id, array( $line ), $this->billing( 'DE' ) );

		// Assert.
		$this->assert_422( $response, 'wcpos_invalid_money', 'quantity null' );
		$this->assertSame( array( '3', '25.184874', '25.184874' ), $this->money_of( $order_id ) );
	}

	public function test_r2g_new_line_with_quantity_omitted_is_saved_at_one_unit(): void {
		// Arrange.
		$this->rates();
		$this->config( true );
		$this->deny( array_merge( self::MONEY, array( Selling_Guard::CUSTOM_LINES ) ) );
		$one  = $this->net( 'DE', '9.99', 1 );
		$line = $this->line( 0, $this->product( '9.99' ), 1, $one );
		unset( $line['quantity'] );

		// Act.
		$response = $this->create( 'DE', array( $line ) );

		// Assert.
		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array(), $this->refused( $response ) );
		$this->assertSame( array( '1', $this->decimal( $one ), $this->decimal( $one ) ), $this->money_of( $this->order_id( $response ) ) );
	}

	// ---- Round 2h: the fractional stored quantity and the pushed quantity on the port path. ----

	/**
	 * A stored DE line of 9.99 at $q (prices include tax), pushed at a pos_data price of 9.99000001 with $money and
	 * quantity $push_q (omitted when null), every money permission and CUSTOM_LINES denied. Returns the response and order id.
	 */
	private function r2h_push( $q, $push_q, callable $money ): array {
		if ( floor( $q ) !== (float) $q ) {
			$this->decimal_qty();
		}
		$this->rates();
		$this->config( true );
		list( $order_id, $item_id, $product ) = $this->born( 'DE', '9.99', $q );
		$line                                 = $this->line( $item_id, $product, $push_q, $money(), '9.99000001' );
		if ( null === $push_q ) {
			unset( $line['quantity'] );
		}
		$this->deny( array_merge( self::MONEY, array( Selling_Guard::CUSTOM_LINES ) ) );

		return array( $this->push_rebased( $order_id, array( $line ), $this->billing( 'DE' ) ), $order_id );
	}

	public function test_r2h_fractional_stored_quantity_with_two_unit_money_and_quantity_omitted_is_refused_and_kept(): void {
		// Arrange and act: stored q 2.5, the money of two units, quantity omitted.
		list( $response, $order_id ) = $this->r2h_push( 2.5, null, fn() => $this->net( 'DE', '9.99000001', 2 ) );

		// Assert: judged at q 2.5, so two units' money is a discount, refused, and the stored line kept.
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( Selling_Guard::DISCOUNTS ), $this->refused( $response ) );
		$this->assertSame( array( '2.5', '20.987395', '20.987395' ), $this->money_of( $order_id ) );
	}

	public function test_r2h_fractional_stored_quantity_with_honest_money_and_quantity_omitted_is_saved(): void {
		// Arrange and act: stored q 2.5, the port's money at q 2.5, quantity omitted (read once the store is set).
		list( $response, $order_id ) = $this->r2h_push( 2.5, null, fn() => $this->net( 'DE', '9.99000001', 2.5 ) );
		$honest                      = $this->net( 'DE', '9.99000001', 2.5 );

		// Assert.
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array(), $this->refused( $response ) );
		$this->assertSame( array( '2.5', $this->decimal( $honest ), $this->decimal( $honest ) ), $this->money_of( $order_id ) );
	}

	public function test_r2h_stored_line_pushed_to_three_with_one_unit_money_is_refused_and_put_back_at_three(): void {
		// Arrange and act: stored q 1, pushed at q 3 with the money of one unit.
		list( $response, $order_id ) = $this->r2h_push( 1, 3, fn() => $this->net( 'DE', '9.99000001', 1 ) );

		// Assert: the pushed quantity wins, so one unit's money at q 3 is a discount, refused, and the line put back at q 3.
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( Selling_Guard::DISCOUNTS ), $this->refused( $response ) );
		$this->assertSame( array( '3', '25.184874', '25.184874' ), $this->money_of( $order_id ) );
	}

	public function test_r2h_stored_line_pushed_from_three_to_one_with_honest_money_is_saved(): void {
		// Arrange and act: stored q 3, pushed at q 1 with the port's money at q 1 (read once the store is set).
		list( $response, $order_id ) = $this->r2h_push( 3, 1, fn() => $this->net( 'DE', '9.99000001', 1 ) );
		$honest                      = $this->net( 'DE', '9.99000001', 1 );

		// Assert.
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array(), $this->refused( $response ) );
		$this->assertSame( array( '1', $this->decimal( $honest ), $this->decimal( $honest ) ), $this->money_of( $order_id ) );
	}
}
