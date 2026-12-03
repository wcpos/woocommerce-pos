<?php
/**
 * Tests for the order write payload shaper.
 *
 * @package WCPOS\WooCommercePOS\Tests\Sync
 */

namespace WCPOS\WooCommercePOS\Tests\Sync;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper;
use WC_Coupon;
use WC_Order;
use WC_Order_Item_Product;
use WCPOS\WooCommercePOS\Sync\Order_Write_Payload;
use WP_UnitTestCase;

/**
 * Pins the create and update shaping pipelines applied to a POS order document
 * before it is forwarded to the stock wc/v3 orders controller.
 *
 * @covers \WCPOS\WooCommercePOS\Sync\Order_Write_Payload
 */
class Test_Order_Write_Payload extends WP_UnitTestCase {
	private const MISC_SKU_PREFIX = 'wcpos-misc-item-no-sku-lookup';

	private const KEPT_LINE_UUID = 'a1f1a7c0-7c0e-4f17-9cc9-0f2ee4051001';

	private const OMITTED_LINE_UUID = 'a1f1a7c0-7c0e-4f17-9cc9-0f2ee4051002';

	/** Probe the real custom line item capability again in the next case. */
	public function tearDown(): void {
		Order_Write_Payload::override_custom_line_item_support( null );
		parent::tearDown();
	}

	/**
	 * `{ id, code: null }` is the POS's deletion marker for a synced coupon line (the
	 * shape wc/v3 honours for every other line collection). Forwarded as-is it is a
	 * codeless coupon line and wc/v3 400s — "item added → coupon added → order saved
	 * → coupon removed → Checkout fails". for_update drops the marker so the
	 * remaining code-set drives wc/v3's remove-and-reapply; the v1 override shares
	 * is_coupon_deletion_marker().
	 *
	 * @dataProvider coupon_deletion_marker_shapes
	 */
	public function test_is_coupon_deletion_marker( $line, bool $expected ): void {
		$this->assertSame( $expected, Order_Write_Payload::is_coupon_deletion_marker( $line ) );
	}

	public function coupon_deletion_marker_shapes(): array {
		return array(
			'synced line, null code'      => array( array( 'id' => 7, 'code' => null ), true ),
			'numeric-string id'           => array( array( 'id' => '7', 'code' => null ), true ),
			'zero id'                     => array( array( 'id' => 0, 'code' => null ), false ),
			'negative id'                 => array( array( 'id' => -1, 'code' => null ), false ),
			'fractional id'               => array( array( 'id' => 1.5, 'code' => null ), false ),
			'exponent string id'          => array( array( 'id' => '1e3', 'code' => null ), false ),
			'signed string id'            => array( array( 'id' => '+7', 'code' => null ), false ),
			'null code without an id'     => array( array( 'code' => null ), false ),
			'no code key (malformed)'     => array( array( 'id' => 7 ), false ),
			'empty code (malformed)'      => array( array( 'id' => 7, 'code' => '' ), false ),
			'live line'                   => array( array( 'id' => 7, 'code' => 'pin10' ), false ),
			'empty line (malformed)'      => array( array(), false ),
			'not an array'                => array( 'pin10', false ),
		);
	}

	/** A deletion marker for the order's only coupon forwards an empty coupon_lines (wc/v3 then removes it). */
	public function test_for_update_turns_a_coupon_deletion_marker_into_a_removal(): void {
		$coupon = new WC_Coupon();
		$coupon->set_code( 'pin10' );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( 1 );
		$coupon->save();
		$order = new WC_Order();
		$order->add_item( $this->line_item( ProductHelper::create_simple_product(), self::KEPT_LINE_UUID ) );
		$order->save();
		$order->apply_coupon( 'pin10' );
		$order->save();
		$coupon_line_id = array_values( $order->get_items( 'coupon' ) )[0]->get_id();

		$removal = ( new Order_Write_Payload() )->for_update(
			$order->get_id(),
			array(
				'coupon_lines' => array(
					array(
						'id'   => $coupon_line_id,
						'code' => null,
					),
				),
			)
		);
		$this->assertSame( array(), $removal['coupon_lines'] );

		// The same marker once the coupon is already gone (a retried push) is a no-op:
		// the sets match and coupon_lines is withheld from the forward.
		$order->remove_coupon( 'pin10' );
		$order->save();
		$retry = ( new Order_Write_Payload() )->for_update(
			$order->get_id(),
			array(
				'coupon_lines' => array(
					array(
						'id'   => $coupon_line_id,
						'code' => null,
					),
				),
			)
		);
		$this->assertArrayNotHasKey( 'coupon_lines', $retry );

		// A genuinely malformed line still reaches wc/v3's "Coupon code is required".
		$malformed = ( new Order_Write_Payload() )->for_update(
			$order->get_id(),
			array( 'coupon_lines' => array( array() ) )
		);
		$this->assertSame( array( array() ), $malformed['coupon_lines'] );
	}

	/** Partial updates reconcile identity without deleting omissions, reconciling coupons, or losing email clears. */
	public function test_for_partial_update_preserves_partial_document_semantics(): void {
		// Arrange.
		$parent    = ProductHelper::create_variation_product();
		$variation = wc_get_product( $parent->get_children()[0] );
		$order     = new WC_Order();
		$kept      = $this->line_item( $variation, self::KEPT_LINE_UUID );
		$kept->set_subtotal( 10 );
		$kept->set_total( 10 );
		$order->add_item( $kept );
		$order->add_item( $this->line_item( $variation, self::OMITTED_LINE_UUID ) );
		$order->save();
		$coupon = new WC_Coupon();
		$coupon->set_code( 'partial-save' );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( 1 );
		$coupon->save();
		$order->apply_coupon( 'partial-save' );
		$this->assertSame( 1, count( $order->get_coupons() ) );
		$payload = array(
			'billing'      => array( 'email' => '' ),
			'coupon_lines' => array( array( 'code' => 'partial-save' ) ),
			'line_items'   => array(
				array(
					'product_id'   => $parent->get_id(),
					'variation_id' => $variation->get_id(),
					'sku'          => 'ACKED-SKU',
					'parent_name'  => null,
					'image'        => array( 'id' => '' ),
					'quantity'     => 3,
					'meta_data'    => array(
						array(
							'key' => '_woocommerce_pos_uuid',
							'value' => self::KEPT_LINE_UUID,
						),
					),
				),
			),
		);

		// Act.
		$forwarded = ( new Order_Write_Payload() )->for_partial_update( $order->get_id(), $payload );

		// Assert. The literal line shape also pins sanitization before identity dedupe.
		$this->assertSame(
			array(
				'billing'      => array( 'email' => '' ),
				'coupon_lines' => array( array( 'code' => 'partial-save' ) ),
				'line_items'   => array(
					array(
						'quantity'  => 3,
						'meta_data' => array(
							array(
								'key' => '_woocommerce_pos_uuid',
								'value' => self::KEPT_LINE_UUID,
							),
						),
						'id'        => $kept->get_id(),
					),
				),
			),
			$forwarded
		);
	}

	/** Moving email tolerance out of the sanitizer must not change create output. */
	public function test_for_create_still_drops_empty_billing_email(): void {
		// Arrange.
		$payload = array(
			'billing' => array(
				'email' => '',
				'first_name' => 'Walk-in',
			),
		);

		// Act.
		$forwarded = ( new Order_Write_Payload() )->for_create( $payload );

		// Assert.
		$this->assertSame( array( 'billing' => array( 'first_name' => 'Walk-in' ) ), $forwarded );
	}

	/**
	 * A create payload drops every value the strict wc/v3 order schema rejects.
	 */
	public function test_for_create_with_pos_only_fields_drops_the_values_wc_rejects(): void {
		// Arrange.
		$payload = array(
			'billing'    => array(
				'email'      => '',
				'first_name' => 'Walk-in',
			),
			'line_items' => array(
				array(
					'product_id'  => 12,
					'quantity'    => 1,
					'parent_name' => null,
					'sku'         => 'CATALOG-SKU',
					'image'       => array(
						'id'  => '',
						'src' => '',
					),
					'meta_data'   => array(
						array(
							'key'           => '_pos_line',
							'value'         => '1',
							'display_key'   => 'POS line',
							'display_value' => '1',
						),
					),
				),
			),
			'meta_data'  => array(
				array(
					'key'           => '_pos_store',
					'value'         => '3',
					'display_key'   => 'Store',
					'display_value' => '3',
				),
			),
		);

		// Act.
		$forwarded = ( new Order_Write_Payload() )->for_create( $payload );

		// Assert.
		$expected = array(
			'billing'    => array( 'first_name' => 'Walk-in' ),
			'line_items' => array(
				array(
					'product_id' => 12,
					'quantity'   => 1,
					'meta_data'  => array(
						array(
							'key'   => '_pos_line',
							'value' => '1',
						),
					),
				),
			),
			'meta_data'  => array(
				array(
					'key'   => '_pos_store',
					'value' => '3',
				),
			),
		);
		$this->assertEquals( $expected, $forwarded );
	}

	/**
	 * A create recovers taxonomy and custom "any" variation choices from their
	 * display fields before forwarding to wc/v3.
	 */
	public function test_for_create_recovers_any_variation_attributes_from_display_fields(): void {
		// Arrange.
		list( $parent, $variation ) = $this->any_variation_product();
		$payload                    = array(
			'line_items' => array(
				array(
					'product_id'   => $parent->get_id(),
					'variation_id' => $variation->get_id(),
					'meta_data'    => array(
						array(
							'key' => 'wrong-case',
							'value' => '',
							'display_key' => 'Size',
							'display_value' => 'small',
						),
						array(
							'key' => 'empty-choice',
							'value' => '',
							'display_key' => 'Fabric',
							'display_value' => '',
						),
						array(
							'key'           => 'size',
							'value'         => '',
							'display_key'   => 'size',
							'display_value' => 'large',
						),
						array(
							'key'           => 'Fabric',
							'value'         => '',
							'display_key'   => 'Fabric',
							'display_value' => 'Cotton',
						),
					),
				),
			),
		);

		// Act.
		$forwarded = ( new Order_Write_Payload() )->for_create( $payload );

		// Assert. The recovered entries are appended in the variation-attribute
		// iteration order, which WordPress does not guarantee — compare as a
		// key-sorted set, not positionally.
		$actual   = $forwarded['line_items'][0]['meta_data'];
		$expected = array(
			array(
				'key' => 'wrong-case',
				'value' => '',
			),
			array(
				'key' => 'empty-choice',
				'value' => '',
			),
			array(
				'key' => 'size',
				'value' => '',
			),
			array(
				'key' => 'Fabric',
				'value' => '',
			),
			array(
				'key' => 'pa_size',
				'value' => 'large',
			),
			array(
				'key' => 'fabric',
				'value' => 'Cotton',
			),
		);
		$by_key = static function ( array $a, array $b ): int {
			return strcmp( (string) ( $a['key'] ?? '' ), (string) ( $b['key'] ?? '' ) );
		};
		usort( $actual, $by_key );
		usort( $expected, $by_key );
		$this->assertEquals( $expected, $actual );
	}

	/**
	 * A partial-document line posted by id alone still recovers a display-only "any"
	 * choice: the stored item supplies the identity the recovery needs, and the
	 * unchanged identity is dropped again before the forward.
	 */
	public function test_for_partial_update_with_a_line_posted_by_id_only_recovers_the_stored_identity(): void {
		// Arrange.
		list( $parent, $variation ) = $this->any_variation_product();
		$order                      = new WC_Order();
		$item                       = $this->line_item( $variation, self::KEPT_LINE_UUID );
		$order->add_item( $item );
		$order->save();
		$payload = array(
			'line_items' => array(
				array(
					'id'        => $item->get_id(),
					'quantity'  => 2,
					'meta_data' => array(
						array(
							'display_key'   => 'size',
							'display_value' => 'large',
						),
					),
				),
			),
		);

		// Act.
		$forwarded = ( new Order_Write_Payload() )->for_partial_update( $order->get_id(), $payload );

		// Assert.
		$line = $forwarded['line_items'][0];
		$this->assertSame( $item->get_id(), $line['id'] );
		$this->assertSame( 2, $line['quantity'] );
		$this->assertArrayNotHasKey( 'product_id', $line, 'An unchanged binding is dropped again after hydration.' );
		$this->assertArrayNotHasKey( 'variation_id', $line );
		// The display-only entry is stripped to an empty entry wc/v3 ignores (no key);
		// the recovered real attribute is appended beside it.
		$this->assertSame(
			array(
				array(
					'key'   => 'pa_size',
					'value' => 'large',
				),
			),
			array_values( array_filter( $line['meta_data'] ) )
		);
		unset( $parent );
	}

	/**
	 * An id-only edit of a SIMPLE line forwards id-only: the hydrated identity is a
	 * no-op binding and is dropped again, so wc/v3 never enters set_product() and the
	 * stored line name and tax class survive a quantity-only edit.
	 */
	public function test_for_partial_update_with_an_id_only_simple_line_forwards_it_id_only(): void {
		// Arrange.
		$product = ProductHelper::create_simple_product();
		$order   = new WC_Order();
		$item    = $this->line_item( $product, self::KEPT_LINE_UUID );
		$order->add_item( $item );
		$order->save();
		$payload = array(
			'line_items' => array(
				array(
					'id'       => $item->get_id(),
					'quantity' => 4,
				),
			),
		);

		// Act.
		$forwarded = ( new Order_Write_Payload() )->for_partial_update( $order->get_id(), $payload );

		// Assert.
		$this->assertSame(
			array(
				'line_items' => array(
					array(
						'id'       => $item->get_id(),
						'quantity' => 4,
					),
				),
			),
			$forwarded
		);
	}

	/**
	 * A variation line re-bound to a different product by posting only the new
	 * product_id must NOT be handed its old variation_id: wc/v3 ranks a variation id
	 * above the product id, so hydrating it would silently keep the old binding.
	 */
	public function test_for_partial_update_with_a_rebinding_product_id_does_not_hydrate_the_old_variation(): void {
		// Arrange.
		$parent    = ProductHelper::create_variation_product();
		$variation = wc_get_product( $parent->get_children()[0] );
		$simple    = ProductHelper::create_simple_product();
		$order     = new WC_Order();
		$item      = $this->line_item( $variation, self::KEPT_LINE_UUID );
		$order->add_item( $item );
		$order->save();
		$payload = array(
			'line_items' => array(
				array(
					'id'         => $item->get_id(),
					'product_id' => $simple->get_id(),
					'quantity'   => 1,
				),
			),
		);

		// Act.
		$forwarded = ( new Order_Write_Payload() )->for_partial_update( $order->get_id(), $payload );

		// Assert: the posted rebind is forwarded as posted.
		$this->assertSame(
			array(
				'line_items' => array(
					array(
						'id'         => $item->get_id(),
						'product_id' => $simple->get_id(),
						'quantity'   => 1,
					),
				),
			),
			$forwarded
		);
	}

	/**
	 * A line posted with its variation but without the parent still recovers a
	 * display-only "any" choice: the missing parent is filled from the stored item.
	 */
	public function test_for_partial_update_with_a_variation_only_line_fills_the_parent_for_recovery(): void {
		// Arrange.
		list( $parent, $variation ) = $this->any_variation_product();
		$order                      = new WC_Order();
		$item                       = $this->line_item( $variation, self::KEPT_LINE_UUID );
		$order->add_item( $item );
		$order->save();
		$payload = array(
			'line_items' => array(
				array(
					'id'           => $item->get_id(),
					'variation_id' => $variation->get_id(),
					'meta_data'    => array(
						array(
							'display_key'   => 'Fabric',
							'display_value' => 'Wool',
						),
					),
				),
			),
		);

		// Act.
		$forwarded = ( new Order_Write_Payload() )->for_partial_update( $order->get_id(), $payload );

		// Assert.
		$line = $forwarded['line_items'][0];
		$this->assertArrayNotHasKey( 'product_id', $line );
		$this->assertArrayNotHasKey( 'variation_id', $line );
		$this->assertSame(
			array(
				array(
					'key'   => 'fabric',
					'value' => 'Wool',
				),
			),
			array_values( array_filter( $line['meta_data'] ) )
		);
		unset( $parent );
	}

	/**
	 * Recovered attributes do not prevent display-only fields from being stripped.
	 */
	public function test_for_create_with_recovered_attribute_still_strips_display_fields(): void {
		// Arrange.
		list( $parent, $variation ) = $this->any_variation_product();
		$payload                    = array(
			'line_items' => array(
				array(
					'product_id'   => $parent->get_id(),
					'variation_id' => $variation->get_id(),
					'meta_data'    => array(
						array(
							'key'           => 'size',
							'value'         => '',
							'display_key'   => 'size',
							'display_value' => 'large',
						),
					),
				),
			),
		);

		// Act.
		$forwarded = ( new Order_Write_Payload() )->for_create( $payload );

		// Assert.
		foreach ( $forwarded['line_items'][0]['meta_data'] as $meta ) {
			$this->assertArrayNotHasKey( 'display_key', $meta );
			$this->assertArrayNotHasKey( 'display_value', $meta );
		}
	}

	/**
	 * A real attribute key already present in posted meta remains authoritative.
	 */
	public function test_for_create_with_real_any_variation_key_does_not_add_a_duplicate(): void {
		// Arrange.
		list( $parent, $variation ) = $this->any_variation_product();
		$payload                    = array(
			'line_items' => array(
				array(
					'product_id'   => $parent->get_id(),
					'variation_id' => $variation->get_id(),
					'meta_data'    => array(
						array(
							'key' => 'pa_size',
							'value' => 'small',
						),
						array(
							'key'           => 'size',
							'value'         => '',
							'display_key'   => 'size',
							'display_value' => 'large',
						),
					),
				),
			),
		);

		// Act.
		$forwarded = ( new Order_Write_Payload() )->for_create( $payload );

		// Assert.
		$this->assertCount(
			1,
			array_filter(
				$forwarded['line_items'][0]['meta_data'],
				static function ( array $meta ): bool {
					return 'pa_size' === ( $meta['key'] ?? null );
				}
			)
		);
		$this->assertEquals( 'small', $forwarded['line_items'][0]['meta_data'][0]['value'] );
	}

	/**
	 * Display fields on a non-variation line are stripped without recovering meta.
	 */
	public function test_for_create_with_non_variation_line_does_not_recover_attributes(): void {
		// Arrange.
		$product = ProductHelper::create_simple_product();
		$payload = array(
			'line_items' => array(
				array(
					'product_id' => $product->get_id(),
					'meta_data'  => array(
						array(
							'key'           => 'size',
							'value'         => '',
							'display_key'   => 'size',
							'display_value' => 'large',
						),
					),
				),
			),
		);

		// Act.
		$forwarded = ( new Order_Write_Payload() )->for_create( $payload );

		// Assert.
		$this->assertEquals(
			array(
				array(
					'key' => 'size',
					'value' => '',
				),
			),
			$forwarded['line_items'][0]['meta_data']
		);
	}

	/**
	 * A misc line forwards the non-colliding sentinel sku and carries its typed
	 * sku as `_sku` item meta.
	 */
	public function test_for_create_with_a_misc_line_forwards_the_sentinel_sku_and_stamps_sku_meta(): void {
		// Arrange: WooCommerce without custom line items (before 11.4).
		Order_Write_Payload::override_custom_line_item_support( false );
		$payload = array(
			'line_items' => array(
				array(
					'product_id' => 0,
					'quantity'   => 1,
					'name'       => 'Miscellaneous',
					'sku'        => 'CUSTOM-1',
				),
			),
		);

		// Act.
		$forwarded = ( new Order_Write_Payload() )->for_create( $payload );

		// Assert.
		$line = $forwarded['line_items'][0];
		$this->assertEquals( 0, $line['product_id'] );
		$this->assertEquals(
			array(
				array(
					'key'   => '_sku',
					'value' => 'CUSTOM-1',
				),
			),
			$line['meta_data']
		);
		$this->assertEquals( self::MISC_SKU_PREFIX, substr( $line['sku'], 0, \strlen( self::MISC_SKU_PREFIX ) ) );
	}

	/**
	 * With custom line items (11.4+), every write shape forwards a misc line with no sku and still stamps `_sku` meta.
	 *
	 * @dataProvider misc_line_write_shapes
	 */
	public function test_misc_line_with_custom_line_items_forwards_no_sku_and_stamps_sku_meta( string $shape ): void {
		// Arrange.
		Order_Write_Payload::override_custom_line_item_support( true );
		$payload = array(
			'line_items' => array(
				array(
					'product_id' => 0,
					'quantity'   => 1,
					'name'       => 'Miscellaneous',
					'sku'        => 'CUSTOM-1',
				),
			),
		);

		// Act.
		$forwarded = $this->shape( $shape, $payload );

		// Assert.
		$line = $forwarded['line_items'][0];
		$this->assertSame( 0, $line['product_id'] );
		$this->assertSame(
			array(
				array(
					'key'   => '_sku',
					'value' => 'CUSTOM-1',
				),
			),
			$line['meta_data']
		);
		$this->assertArrayNotHasKey( 'sku', $line );
	}

	/**
	 * With custom line items, a misc line posted by id is forwarded without `variation_id`, so 11.4 cannot bind it to a variation.
	 *
	 * @dataProvider misc_line_update_shapes
	 */
	public function test_existing_misc_line_with_custom_line_items_forwards_no_variation_id( string $shape ): void {
		// Arrange.
		Order_Write_Payload::override_custom_line_item_support( true );
		$payload = array(
			'line_items' => array(
				array(
					'id'           => 4242,
					'product_id'   => 0,
					'variation_id' => 4343,
					'quantity'     => 1,
					'name'         => 'Miscellaneous',
					'sku'          => 'CUSTOM-1',
				),
			),
		);

		// Act.
		$forwarded = $this->shape( $shape, $payload );

		// Assert.
		$line = $forwarded['line_items'][0];
		$this->assertArrayNotHasKey( 'variation_id', $line );
		$this->assertArrayNotHasKey( 'sku', $line );
		$this->assertSame( 4242, $line['id'] );
	}

	/**
	 * With custom line items, a misc line with no sku key is still forwarded without `variation_id`.
	 *
	 * @dataProvider misc_line_write_shapes
	 */
	public function test_misc_line_with_custom_line_items_and_no_sku_forwards_no_variation_id( string $shape ): void {
		// Arrange.
		Order_Write_Payload::override_custom_line_item_support( true );
		$payload = array(
			'line_items' => array(
				array(
					'product_id'   => 0,
					'variation_id' => 4343,
					'quantity'     => 1,
					'name'         => 'Miscellaneous',
				),
			),
		);

		// Act.
		$forwarded = $this->shape( $shape, $payload );

		// Assert.
		$line = $forwarded['line_items'][0];
		$this->assertArrayNotHasKey( 'variation_id', $line );
		$this->assertSame( 0, $line['product_id'] );
		$this->assertArrayNotHasKey( 'sku', $line );
	}

	/** The three payload shapes a misc line is forwarded through. */
	public function misc_line_write_shapes(): array {
		return array(
			'create'         => array( 'for_create' ),
			'update'         => array( 'for_update' ),
			'partial update' => array( 'for_partial_update' ),
		);
	}

	/** The two payload shapes an existing misc line is forwarded through. */
	public function misc_line_update_shapes(): array {
		return array(
			'update'         => array( 'for_update' ),
			'partial update' => array( 'for_partial_update' ),
		);
	}

	/** An unknown class has no capability, and probing it must not warn (class_uses() warns on a class it cannot load). */
	public function test_controller_accepts_custom_line_items_with_an_unknown_class_returns_false_without_a_warning(): void {
		// Arrange.
		$captured = array();
		set_error_handler(
			static function ( int $errno, string $errstr ) use ( &$captured ): bool {
				$captured[] = $errstr;
				return true;
			}
		);

		// Act.
		try {
			$accepts = Order_Write_Payload::controller_accepts_custom_line_items( 'WCPOS_No_Such_Controller_' . wp_generate_password( 8, false ) );
		} finally {
			restore_error_handler();
		}

		// Assert.
		$this->assertFalse( $accepts );
		$this->assertSame( array(), $captured );
	}

	/** A class that exists but uses no traits has no capability. */
	public function test_controller_accepts_custom_line_items_with_a_traitless_class_returns_false(): void {
		$this->assertFalse( Order_Write_Payload::controller_accepts_custom_line_items( \stdClass::class ) );
	}

	/** The probe follows the bundled WooCommerce: true from 11.4.0-beta.1, false before. */
	public function test_controller_accepts_custom_line_items_on_the_wc_v3_controller_follows_the_woocommerce_version(): void {
		$this->assertTrue( class_exists( 'WC_REST_Orders_Controller' ) );
		$this->assertSame( version_compare( WC_VERSION, '11.4.0-beta.1', '>=' ), Order_Write_Payload::controller_accepts_custom_line_items( 'WC_REST_Orders_Controller' ) );
	}

	/**
	 * D1: only with custom line items is a NEW misc line with no usable name named 'Product' (11.4 rejects it unnamed).
	 *
	 * @dataProvider empty_name_expectations
	 */
	public function test_misc_line_with_an_empty_name_is_named_product_only_with_custom_line_items( bool $supported, array $expected ): void {
		// Arrange.
		Order_Write_Payload::override_custom_line_item_support( $supported );
		$line    = array(
			'product_id' => 0,
			'quantity'   => 1,
			'total'      => '5.00',
		);
		$payload = array( 'line_items' => array( $line, $line + array( 'name' => '' ), $line + array( 'name' => '   ' ), $line + array( 'id' => 42, 'name' => '' ) ) );

		// Act.
		$lines = ( new Order_Write_Payload() )->for_create( $payload )['line_items'];

		// Assert.
		$this->assertSame( $expected, array_map( static function ( array $l ) { return $l['name'] ?? null; }, $lines ) );
	}

	/** Forced capability and the names each of the four lines forwards. */
	public function empty_name_expectations(): array {
		return array(
			'custom line items'    => array( true, array( 'Product', 'Product', 'Product', '' ) ),
			'no custom line items' => array( false, array( null, '', '   ', '' ) ),
		);
	}

	/** Shape a payload through a public write shape; updates use an id that resolves to no order. */
	private function shape( string $shape, array $payload ): array {
		$writer = new Order_Write_Payload();
		return 'for_create' === $shape ? $writer->for_create( $payload ) : $writer->{$shape}( 999999999, $payload );
	}

	/**
	 * An update restores the posted line's id from its POS UUID and appends a
	 * wc/v3 deletion marker for the stored line the document omitted.
	 */
	public function test_for_update_with_an_omitted_line_restores_ids_and_marks_the_omission_for_removal(): void {
		// Arrange.
		$product = ProductHelper::create_simple_product(
			array(
				'regular_price' => 10,
				'price'         => 10,
			)
		);
		$order   = new WC_Order();
		$kept    = $this->line_item( $product, self::KEPT_LINE_UUID );
		$omitted = $this->line_item( $product, self::OMITTED_LINE_UUID );
		$order->add_item( $kept );
		$order->add_item( $omitted );
		$order->save();

		$payload = array(
			'line_items' => array(
				array(
					'product_id' => $product->get_id(),
					'quantity'   => 3,
					'meta_data'  => array(
						array(
							'key'   => '_woocommerce_pos_uuid',
							'value' => self::KEPT_LINE_UUID,
						),
					),
				),
			),
		);

		// Act.
		$forwarded = ( new Order_Write_Payload() )->for_update( $order->get_id(), $payload );

		// Assert. The kept line's binding is unchanged, so its identity is dropped
		// too (set_product() would otherwise copy the catalog name onto it).
		$expected = array(
			'line_items' => array(
				array(
					'quantity'  => 3,
					'meta_data' => array(
						array(
							'key'   => '_woocommerce_pos_uuid',
							'value' => self::KEPT_LINE_UUID,
						),
					),
					'id'        => $kept->get_id(),
				),
				array(
					'id'         => $omitted->get_id(),
					'product_id' => null,
				),
			),
		);
		$this->assertEquals( $expected, $forwarded );
	}

	/**
	 * An update whose requested coupon codes already match the stored order drops
	 * coupon_lines entirely, so wc/v3 never re-applies them and the line ids stay stable.
	 */
	public function test_for_update_with_unchanged_coupon_codes_drops_coupon_lines_from_the_forward(): void {
		// Arrange.
		$coupon = new WC_Coupon();
		$coupon->set_code( 'save5' );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( 5.0 );
		$coupon->save();

		$product = ProductHelper::create_simple_product(
			array(
				'regular_price' => 10,
				'price'         => 10,
			)
		);
		$order   = new WC_Order();
		$item    = $this->line_item( $product, self::KEPT_LINE_UUID );
		$item->set_subtotal( 10 );
		$item->set_total( 10 );
		$order->add_item( $item );
		$order->save();
		$order->apply_coupon( 'save5' );
		$this->assertEquals( 1, \count( $order->get_coupons() ) );

		$payload = array(
			'coupon_lines' => array(
				array(
					'id'   => 4242,
					'code' => 'SAVE5',
				),
			),
		);

		// Act.
		$forwarded = ( new Order_Write_Payload() )->for_update( $order->get_id(), $payload );

		// Assert.
		$this->assertEquals( array(), $forwarded );
	}

	/**
	 * Pins the load-bearing step order: the variation-identity dedupe must read the
	 * FORWARDED line shape, i.e. run AFTER the sku has been stripped. Hoisting it
	 * above the sanitization makes the still-present sku look like a re-binding, the
	 * no-op identity survives the forward, and the duplicate `pa_*` meta bug returns.
	 */
	public function test_for_update_with_an_unchanged_variation_line_drops_identity_after_the_sku_is_stripped(): void {
		// Arrange.
		$variable   = ProductHelper::create_variation_product();
		$variations = $variable->get_children();
		$variation  = wc_get_product( $variations[0] );

		$order = new WC_Order();
		$item  = $this->line_item( $variation, self::KEPT_LINE_UUID );
		$order->add_item( $item );
		$order->save();

		$payload = array(
			'line_items' => array(
				array(
					'id'           => $item->get_id(),
					'quantity'     => 1,
					'product_id'   => $variable->get_id(),
					'variation_id' => $variation->get_id(),
					// Present on every acked full-document re-push; wc/v3's get_product_id()
					// ranks it above the ids, so the dedupe must not see it.
					'sku'          => 'ACKED-VARIATION-SKU',
				),
			),
		);

		// Act.
		$forwarded = ( new Order_Write_Payload() )->for_update( $order->get_id(), $payload );

		// Assert: sku stripped first, so the unchanged binding is recognised and dropped.
		$expected = array(
			'line_items' => array(
				array(
					'id'       => $item->get_id(),
					'quantity' => 1,
				),
			),
		);
		$this->assertEquals( $expected, $forwarded );
	}

	/**
	 * A removed variation line keeps its wc/v3 deletion marker. The WCPOS client tombstones
	 * a settled line by posting the FULL line with `product_id: null`, so the acked
	 * `variation_id` (and sku) still ride along and the line reads as an unchanged
	 * binding to the identity dedupe — which then dropped `product_id`, the very key
	 * wc/v3 removes on, and the variation came back on every save.
	 */
	public function test_for_update_with_a_removed_variation_line_keeps_the_null_product_id_marker(): void {
		// Arrange.
		$variable   = ProductHelper::create_variation_product();
		$variations = $variable->get_children();
		$variation  = wc_get_product( $variations[0] );

		$order = new WC_Order();
		$item  = $this->line_item( $variation, self::KEPT_LINE_UUID );
		$order->add_item( $item );
		$order->save();

		$payload = array(
			'line_items' => array(
				array(
					'id'           => $item->get_id(),
					'quantity'     => 1,
					'product_id'   => null,
					'variation_id' => $variation->get_id(),
					'sku'          => 'ACKED-VARIATION-SKU',
					'meta_data'    => array(
						array(
							'key'   => '_woocommerce_pos_uuid',
							'value' => self::KEPT_LINE_UUID,
						),
					),
				),
			),
		);

		// Act.
		$forwarded = ( new Order_Write_Payload() )->for_update( $order->get_id(), $payload );

		// Assert: the marker survives the forward; the dedupe leaves the tombstone alone.
		$this->assertCount( 1, $forwarded['line_items'] );
		$line = $forwarded['line_items'][0];
		$this->assertSame( $item->get_id(), $line['id'] );
		$this->assertArrayHasKey( 'product_id', $line );
		$this->assertNull( $line['product_id'] );
		$this->assertArrayNotHasKey( 'sku', $line );
	}

	/**
	 * When the id no longer resolves to an order, every order-reading step no-ops
	 * and the forward carries only the create-side schema sanitization.
	 */
	public function test_for_update_with_an_unresolvable_order_id_applies_only_the_schema_sanitization(): void {
		// Arrange.
		$payload = array(
			'billing'      => array( 'email' => null ),
			'line_items'   => array(
				array(
					'id'          => 7,
					'product_id'  => 3,
					'parent_name' => null,
					'sku'         => 'CATALOG-SKU',
				),
			),
			'coupon_lines' => array(
				array(
					'id'   => 9,
					'code' => 'save5',
				),
			),
		);

		// Act.
		$forwarded = ( new Order_Write_Payload() )->for_update( 999999999, $payload );

		// Assert: no ids reconciled, no removal markers, coupon ids untouched.
		$expected = array(
			'billing'      => array(),
			'line_items'   => array(
				array(
					'id'         => 7,
					'product_id' => 3,
				),
			),
			'coupon_lines' => array(
				array(
					'id'   => 9,
					'code' => 'save5',
				),
			),
		);
		$this->assertEquals( $expected, $forwarded );
	}

	/**
	 * Build an unsaved product line item carrying a stable POS UUID.
	 *
	 * @param \WC_Product $product Product to bind the line to.
	 * @param string      $uuid    Stable POS line UUID.
	 *
	 * @return WC_Order_Item_Product
	 */
	private function line_item( $product, string $uuid ): WC_Order_Item_Product {
		$item = new WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_quantity( 1 );
		$item->add_meta_data( '_woocommerce_pos_uuid', $uuid, true );

		return $item;
	}

	/**
	 * Build a variation whose taxonomy and custom attributes both accept any value.
	 *
	 * @return array{0: \WC_Product_Variable, 1: \WC_Product_Variation}
	 */
	private function any_variation_product(): array {
		$parent = ProductHelper::create_variation_product();

		$fabric = new \WC_Product_Attribute();
		$fabric->set_name( 'Fabric' );
		$fabric->set_options( array( 'Cotton', 'Wool' ) );
		$fabric->set_visible( true );
		$fabric->set_variation( true );

		$attributes   = array_values( $parent->get_attributes() );
		$attributes[] = $fabric;
		$parent->set_attributes( $attributes );
		$parent->save();

		$variation = wc_get_product( $parent->get_children()[0] );
		$variation->set_attributes(
			array(
				'pa_size' => '',
				'fabric'  => '',
			)
		);
		$variation->save();

		return array( $parent, $variation );
	}
}
