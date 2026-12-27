<?php
/**
 * Attribute term changes reach the till.
 *
 * Reordering, renaming or deleting the terms of a global attribute, or editing
 * the attribute, changes what a product serves without saving the product. The
 * journal owes those products one row each, written at the end of the request.
 *
 * @package WCPOS\WooCommercePOS\Tests\Sync
 */

namespace WCPOS\WooCommercePOS\Tests\Sync;

// phpcs:disable Squiz.Commenting, Generic.Commenting -- Compact coverage matrix documentation.

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper;
use WC_Product;
use WC_Product_Attribute;
use WC_Product_Simple;
use WC_Product_Variable;
use WC_Product_Variation;
use WCPOS\WooCommercePOS\Sync\Sync_Journal;

/**
 * @covers \WCPOS\WooCommercePOS\Sync\Sync_Journal
 */
class Test_Sync_Journal_Attribute_Changes extends Sync_Store_Test_Case {
	use Sync_Observer_Unhook_Trait;

	/** @var int Makes every attribute slug unique in the process. */
	private static $counter = 0;

	/** @var Sync_Journal */
	private $journal;

	/** @var array Attribute under test: small, medium, large. */
	private $attribute;

	/** @var int Variable product with small and large. */
	private $product_id;

	/** @var int[] Its two variations. */
	private $variation_ids = array();

	/** @var int Product without the attribute. */
	private $unrelated_id;

	/** @var int Journal head before the change under test. */
	private $cursor;

	public function setUp(): void {
		parent::setUp();
		$this->journal = new Sync_Journal();
		$this->journal->register_hooks();

		$this->attribute = $this->create_attribute();
		list( $small, , $large ) = $this->attribute['term_ids'];

		$this->product_id = $this->create_product( new WC_Product_Variable(), array( array( $this->attribute, array( $small, $large ) ) ) );
		foreach ( array( $small, $large ) as $term_id ) {
			$variation = new WC_Product_Variation();
			$variation->set_parent_id( $this->product_id );
			$variation->set_regular_price( '10' );
			$variation->set_attributes( array( $this->attribute['attribute_taxonomy'] => get_term( $term_id )->slug ) );
			$this->variation_ids[] = $variation->save();
		}
		$this->unrelated_id = $this->create_product( new WC_Product_Simple(), array() );

		$this->start_request();
	}

	public function tearDown(): void {
		Sync_Journal::reset_request_state();
		$this->remove_observer_callbacks( array( $this->journal ) );
		// By key: WooCommerce before 11.4 registers a renamed attribute as an alias that keeps its old name.
		foreach ( array_keys( $GLOBALS['wp_taxonomies'] ) as $taxonomy ) {
			if ( 0 === strpos( $taxonomy, 'pa_fit' ) ) {
				unregister_taxonomy( $taxonomy );
				unset( $GLOBALS['wc_product_attributes'][ $taxonomy ] );
			}
		}
		parent::tearDown();
	}

	public function test_reorder_writes_one_product_row_at_the_flush(): void {
		// Act.
		$this->drag_last_term_first();

		// Assert.
		$this->assertSame( array(), $this->rows(), 'Nothing may land before the end of the request.' );
		$this->journal->flush_pending_attribute_changes();
		$this->assertSame( array( "product:{$this->product_id}" ), $this->rows() );
		$this->journal->flush_pending_attribute_changes();
		$this->assertCount( 1, $this->rows(), 'A second flush owes nothing.' );
	}

	public function test_reorder_skips_products_with_one_term_of_the_attribute(): void {
		// Arrange: one term of the moved attribute plus one of another attribute.
		$other = $this->create_attribute();
		$this->create_product(
			new WC_Product_Simple(),
			array(
				array( $this->attribute, array( $this->attribute['term_ids'][2] ) ),
				array( $other, array( $other['term_ids'][0] ) ),
			)
		);
		$this->start_request();

		// Act.
		$this->drag_last_term_first();
		$this->journal->flush_pending_attribute_changes();

		// Assert.
		$this->assertSame( array( "product:{$this->product_id}" ), $this->rows() );
	}

	public function test_rename_writes_the_product_and_its_variations(): void {
		// Act.
		wp_update_term( $this->attribute['term_ids'][0], $this->attribute['attribute_taxonomy'], array( 'name' => 'Extra small' ) );
		$this->assertSame( array(), $this->rows() );
		$this->journal->flush_pending_attribute_changes();

		// Assert.
		$this->assertSame( $this->product_and_variation_rows(), $this->rows() );
	}

	public function test_term_deletion_writes_the_products_that_had_it(): void {
		// Act.
		wp_delete_term( $this->attribute['term_ids'][0], $this->attribute['attribute_taxonomy'] );
		$this->assertSame( array(), $this->rows() );
		$this->journal->flush_pending_attribute_changes();

		// Assert.
		$this->assertSame( $this->product_and_variation_rows(), $this->rows() );
	}

	/**
	 * @dataProvider attribute_edits
	 */
	public function test_attribute_edit_writes_the_product_and_its_variations( array $edit ): void {
		// Act.
		$this->assertIsInt( wc_update_attribute( $this->attribute['attribute_id'], $edit ) );
		$this->assertSame( array(), $this->rows() );
		$this->journal->flush_pending_attribute_changes();

		// Assert.
		$this->assertSame( $this->product_and_variation_rows(), $this->rows() );
	}

	public static function attribute_edits(): array {
		return array(
			'default sort order' => array( array( 'order_by' => 'name' ) ),
			'label'              => array( array( 'name' => 'Fit guide' ) ),
			'slug'               => array( array( 'slug' => 'fit-renamed' ) ),
		);
	}

	public function test_attribute_deletion_writes_the_product_and_its_variations(): void {
		// Act.
		$this->assertTrue( wc_delete_attribute( $this->attribute['attribute_id'] ) );
		$this->journal->flush_pending_attribute_changes();

		// Assert.
		$this->assertSame( $this->product_and_variation_rows(), $this->rows() );
	}

	public function test_several_changes_in_one_request_write_one_row_per_id(): void {
		// Act.
		$this->drag_last_term_first();
		wp_update_term( $this->attribute['term_ids'][0], $this->attribute['attribute_taxonomy'], array( 'name' => 'Extra small' ) );
		wc_update_attribute( $this->attribute['attribute_id'], array( 'order_by' => 'name' ) );
		$this->journal->flush_pending_attribute_changes();

		// Assert.
		$this->assertSame( $this->product_and_variation_rows(), $this->rows() );
	}

	public function test_trashed_draft_and_foreign_posts_get_no_live_row(): void {
		// Arrange: all of them carry the renamed term.
		$term_id = $this->attribute['term_ids'][0];
		$trashed = $this->create_product( new WC_Product_Simple(), array( array( $this->attribute, array( $term_id ) ) ) );
		wp_trash_post( $trashed );
		foreach ( array( array( 'product', 'auto-draft' ), array( 'post', 'publish' ) ) as list( $type, $status ) ) {
			$post_id = self::factory()->post->create(
				array(
					'post_type'   => $type,
					'post_status' => $status,
				)
			);
			wp_set_object_terms( $post_id, $term_id, $this->attribute['attribute_taxonomy'] );
		}
		$this->start_request();

		// Act.
		wp_update_term( $term_id, $this->attribute['attribute_taxonomy'], array( 'name' => 'Extra small' ) );
		$this->journal->flush_pending_attribute_changes();

		// Assert.
		$this->assertSame( $this->product_and_variation_rows(), $this->rows() );
	}

	public function test_other_term_meta_is_ignored_and_category_order_still_lands_at_once(): void {
		// Arrange.
		$category = self::factory()->term->create( array( 'taxonomy' => 'product_cat' ) );
		$this->start_request();

		// Act and assert: another key on an attribute term.
		update_term_meta( $this->attribute['term_ids'][0], 'swatch', '#fff' );
		$this->journal->flush_pending_attribute_changes();
		$this->assertSame( array(), $this->rows() );

		// Act and assert: a tracked taxonomy does not wait for the flush.
		update_term_meta( $category, 'order', 7 );
		$this->assertSame( array( "category:{$category}" ), $this->rows() );
		$this->journal->flush_pending_attribute_changes();
		$this->assertCount( 1, $this->rows() );
	}

	public function test_register_hooks_flushes_attribute_changes_last_on_shutdown(): void {
		$this->assertSame( PHP_INT_MAX, has_action( 'shutdown', array( $this->journal, 'flush_pending_attribute_changes' ) ) );
	}

	private function create_attribute(): array {
		return ProductHelper::create_attribute( 'fit' . ( ++self::$counter ), array( 'Small', 'Medium', 'Large' ) );
	}

	/**
	 * Save a product carrying the given terms.
	 *
	 * @param WC_Product $product    Unsaved product.
	 * @param array      $attributes Pairs of attribute and term ids.
	 */
	private function create_product( WC_Product $product, array $attributes ): int {
		$rows = array();
		foreach ( $attributes as list( $data, $term_ids ) ) {
			$attribute = new WC_Product_Attribute();
			$attribute->set_id( $data['attribute_id'] );
			$attribute->set_name( $data['attribute_taxonomy'] );
			$attribute->set_options( $term_ids );
			$attribute->set_visible( true );
			$attribute->set_variation( $product instanceof WC_Product_Variable );
			$rows[] = $attribute;
		}
		$product->set_name( 'Attribute fixture' );
		$product->set_attributes( $rows );

		return $product->save();
	}

	/** Forget what the fixtures owe and wrote, as a new request would. */
	private function start_request(): void {
		Sync_Journal::reset_request_state();
		$this->cursor = $this->journal->head_sequence();
	}

	/** The admin drag: the last term lands before the first. */
	private function drag_last_term_first(): void {
		list( $first, , $last ) = $this->attribute['term_ids'];
		wc_reorder_terms( get_term( $last ), $first, $this->attribute['attribute_taxonomy'] );
	}

	private function product_and_variation_rows(): array {
		$rows = array( "product:{$this->product_id}" );
		foreach ( $this->variation_ids as $variation_id ) {
			$rows[] = "variation:{$variation_id}";
		}
		return $rows;
	}

	/** Every row since the cursor as `type:id`, once each row proved to be a plain live pointer. */
	private function rows(): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . $this->journal->table_name() . ' WHERE sequence > %d ORDER BY object_type, object_id, sequence', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Known internal table name.
				$this->cursor
			),
			ARRAY_A
		);
		return array_map(
			function ( array $row ): string {
				$this->assertSame( array( '0', '', 'hook' ), array( $row['deleted'], $row['revision'], $row['origin'] ) );
				return $row['object_type'] . ':' . $row['object_id'];
			},
			$rows
		);
	}
}
