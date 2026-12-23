<?php
/**
 * Session figure memory bounds (woocommerce-pos#2939).
 *
 * Repo place: tests/includes/Services/Test_Session_Figures_Memory.php
 *
 * @package WCPOS\WooCommercePOS\Tests\Services
 */

namespace WCPOS\WooCommercePOS\Tests\Services;

use WCPOS\WooCommercePOS\Services\Order_Meta_Store;
use WCPOS\WooCommercePOS\Services\Session_Figures;
use WCPOS\WooCommercePOS\Tests\API\WCPOS_REST_Unit_Test_Case;
use WCPOS\WooCommercePOS\Tests\Helpers\Ledger_Seed;

/** The session detail figures hold a bounded record per row, never whole ledgers or orders. */
class Test_Session_Figures_Memory extends WCPOS_REST_Unit_Test_Case {
	use Closure_Test_Fixture;

	/** Orders in the small and the large measured session. */
	private const SMALL = 30;
	private const LARGE = 180;

	/**
	 * Bytes a figures instance may keep per extra order once the detail read is done.
	 *
	 * Today a full decoded ledger row is ~5.8 KB (cash) to ~12 KB (card with events and a
	 * receipt), plus the refund objects and their parents: ~9-10 KB per order on this seed.
	 * A slim leg is ~1.1 KB and a slim refund record ~1.5 KB per tenth order: ~1.3 KB.
	 */
	private const MAX_BYTES_PER_ORDER = 3000;

	/** Ledger keys that carry no figure and must not be memoised. */
	private const HEAVY_KEYS = array( 'commands', 'events', 'seen_events', 'receipt', 'provider_refs', 'refunds' );

	/** The detail route's figures grow by a slim record per order, not by the whole ledger row. */
	public function test_detail_figures_hold_a_slim_record_per_row_not_whole_ledgers(): void {
		// Arrange: a warm-up session loads classes, options, gateways and salts once.
		$warm   = $this->seed_session( 3 );
		$small  = $this->seed_session( self::SMALL );
		$large  = $this->seed_session( self::LARGE );
		$second = $this->seed_session( self::LARGE );
		$this->forget_seeded( array_merge( $warm['ids'], $small['ids'], $large['ids'], $second['ids'] ) );
		$this->detail_read( Session_Figures::for_session( $warm['session'] ) );

		// Act.
		list( $small_figures, $small_held ) = $this->held_after_detail_read( $small['session'] );
		list( $large_figures, $large_held ) = $this->held_after_detail_read( $large['session'] );
		list( , $second_held )              = $this->held_after_detail_read( $second['session'] );

		// A PHP array elsewhere in the process can double during one read and add 2 MiB
		// (seen on PHP 7.4, #3121). It cannot double during both reads, while a real leak shows in both.
		$large_held = min( $large_held, $second_held );

		// Assert: the seed is real, so the growth below is not vacuous.
		$this->assertCount( self::SMALL, $small_figures->ledger_rows() );
		$this->assertCount( self::LARGE, $large_figures->ledger_rows() );
		$this->assertCount( intdiv( self::LARGE - 1, 10 ) + 1, $large_figures->refund_ids() );
		$per_order = ( $large_held - $small_held ) / ( self::LARGE - self::SMALL );
		$this->assertLessThan(
			self::MAX_BYTES_PER_ORDER,
			$per_order,
			sprintf( 'figures keep %.0f bytes per extra order (small %d, large %d bytes held)', $per_order, $small_held, $large_held )
		);
	}

	/** After every figure the X-report needs, no order or refund object and no heavy ledger key is memoised. */
	public function test_figures_after_detail_and_report_reads_retain_no_order_objects_or_heavy_keys(): void {
		// Arrange.
		$seed = $this->seed_session( 12 );
		$this->forget_seeded( $seed['ids'] );
		$figures = Session_Figures::for_session( $seed['session'] );

		// Act: the detail route, then the X-report reads that load refunds.
		$this->detail_read( $figures );
		$figures->payment_methods();
		$figures->period_amounts();
		$figures->refund_count();
		$figures->tax_rates();
		$figures->refunds();

		// Assert: no WooCommerce order or refund hides inside any memoised array.
		$memo = new \ReflectionProperty( Session_Figures::class, 'memo' );
		if ( 80100 > PHP_VERSION_ID ) {
			$memo->setAccessible( true );
		}
		$walk = function ( $value ) use ( &$walk ): void {
			$this->assertNotInstanceOf( \WC_Abstract_Order::class, $value );
			if ( is_array( $value ) ) {
				foreach ( $value as $entry ) {
					$walk( $entry );
				}
			}
		};
		$walk( $memo->getValue( $figures ) );

		// Assert: every memoised leg is slim.
		$heavy = array_flip( self::HEAVY_KEYS );
		foreach ( $figures->legs() as $order_id => $legs ) {
			foreach ( $legs as $leg ) {
				$this->assertSame( array(), array_keys( array_intersect_key( $leg, $heavy ) ), "a leg of order $order_id keeps heavy keys" );
			}
		}

		// Assert: neither the refunds nor their parents stay in WooCommerce's or WordPress's caches.
		$this->assertCount( 2, $figures->refund_ids() );
		$this->assertCount( 2, $seed['refund_parents'] );
		foreach ( array_merge( $figures->refund_ids(), $seed['refund_parents'] ) as $id ) {
			$this->assert_uncached( (int) $id );
		}
	}

	/**
	 * Run what `GET /wcpos/v2/sessions/<id>` builds, in its order, keeping only the instance.
	 *
	 * @param Session_Figures $figures Figures.
	 */
	private function detail_read( Session_Figures $figures ): void {
		$figures->movements();
		$figures->sales_count();
		$figures->order_ids();
		$figures->ledger_row_ids();
		$figures->ledger_rows();
		$figures->refund_ids();
		$figures->refund_versions();
		$figures->expected();
		$figures->terms();
	}

	/**
	 * Bytes a fresh figures instance keeps after the detail read.
	 *
	 * @param array $session Session.
	 * @return array{0: Session_Figures, 1: int}
	 */
	private function held_after_detail_read( array $session ): array {
		global $wpdb;
		$wpdb->queries = array();
		gc_collect_cycles();
		$before  = memory_get_usage();
		$figures = Session_Figures::for_session( $session );
		$this->detail_read( $figures );
		$wpdb->queries = array();
		gc_collect_cycles();
		return array( $figures, memory_get_usage() - $before );
	}

	/**
	 * An open session with one captured row per order, cash and card alternating, and a
	 * session refund on every tenth order.
	 *
	 * @param int $orders Orders.
	 * @return array{session: array, ids: int[], refund_parents: int[]}
	 */
	private function seed_session( int $orders ): array {
		$session = $this->closure_session( null, 'open' );
		$ids     = array();
		$parents = array();
		for ( $i = 0; $i < $orders; $i++ ) {
			$order = new \WC_Order();
			$order->set_created_via( 'woocommerce-pos' );
			$order->set_total( '20' );
			$order->save();
			$row = array(
				'id'         => wp_generate_uuid4(),
				'method_id'  => 'pos_cash',
				'kind'       => 'cash',
				'amount'     => '20',
				'status'     => 'captured',
				'session_id' => $session['id'],
			);
			if ( 1 === $i % 2 ) {
				$row = array_merge( $row, $this->card_detail() );
			}
			Ledger_Seed::rows( $order, array( $row ), false );
			$ids[] = $order->get_id();
			if ( 0 === $i % 10 ) {
				$refund = new \WC_Order_Refund();
				$refund->set_parent_id( $order->get_id() );
				$refund->set_amount( '2' );
				$refund->update_meta_data( '_wcpos_session', $session['id'] );
				$refund->save();
				$ids[]     = $refund->get_id();
				$parents[] = $order->get_id();
			}
		}
		return array(
			'session'        => $session,
			'ids'            => $ids,
			'refund_parents' => $parents,
		);
	}

	/** What a terminal card row carries besides its money: provider refs, receipt, reader log. */
	private function card_detail(): array {
		$events = array();
		$seen   = array();
		for ( $e = 0; $e < 6; $e++ ) {
			$events[] = array(
				'at'      => '2026-11-30T10:11:1' . $e . '+00:00',
				'type'    => 'reader.status',
				'message' => 'Waiting for card',
				'level'   => 'info',
			);
			$seen[]   = 'evt_' . bin2hex( random_bytes( 12 ) );
		}
		return array(
			'method_id'     => 'pos_card',
			'kind'          => 'card',
			'provider_refs' => array(
				'payment_intent' => 'pi_' . bin2hex( random_bytes( 12 ) ),
				'charge'         => 'ch_' . bin2hex( random_bytes( 12 ) ),
			),
			'receipt'       => array(
				'brand'       => 'visa',
				'last4'       => '4242',
				'auth_code'   => '123456',
				'entry_mode'  => 'contactless',
				'application' => 'VISA CREDIT',
			),
			'events'        => $events,
			'seen_events'   => $seen,
		);
	}

	/**
	 * Drop the seeding's cached copies so the measured reads start from storage.
	 *
	 * @param int[] $ids Order and refund ids.
	 */
	private function forget_seeded( array $ids ): void {
		foreach ( $ids as $id ) {
			Order_Meta_Store::forget( $id );
		}
	}

	/**
	 * Neither WooCommerce nor WordPress keeps this order cached.
	 *
	 * @param int $id Order or refund id.
	 */
	private function assert_uncached( int $id ): void {
		$this->assertFalse( wp_cache_get( 'order-items-' . $id, 'orders' ), "items of $id are cached" );
		$this->assertFalse( wp_cache_get( \WC_Order::generate_meta_cache_key( $id, 'orders' ), 'orders' ), "meta of $id is cached" );
		$this->assertFalse( wp_cache_get( $id, 'posts' ), "post $id is cached" );
		$this->assertFalse( wp_cache_get( $id, 'post_meta' ), "post meta of $id is cached" );
		if ( class_exists( \Automattic\WooCommerce\Caches\OrderCache::class ) ) {
			$this->assertNull( wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->get( $id ), "order $id is cached" );
		}
	}
}
