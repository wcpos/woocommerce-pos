<?php
/**
 * Shared v1 <-> v2 Read Lane parity probes for order Collection Rules.
 *
 * @package WCPOS\WooCommercePOS\Tests\Sync
 */

namespace WCPOS\WooCommercePOS\Tests\Sync;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\CustomerHelper;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use WC_Order;

/**
 * The headline test the Collection Rules module exists to make writable: the SAME query,
 * dispatched down both Read Lanes, must come back as the same id sequence.
 *
 * Each consuming class fixes one storage, so the matrix is
 * (4 sorts x 2 directions x 2 storages) plus the POS filters. Before the module, only one
 * lane's behaviour existed in each place, so the two could not be compared at all.
 */
trait Collection_Rules_Parity_Tests {
	/**
	 * Whether this storage sorts `payment_method` by the gateway id column.
	 *
	 * HPOS does (`wc_orders.payment_method`); legacy storage sorts the merchant-visible
	 * `_payment_method_title` meta. See the parity pin in `Sync\Collection_Rules`.
	 *
	 * A method, not a property: PHP rejects a consuming class that redeclares a trait
	 * property with a different default.
	 *
	 * @return bool
	 */
	protected function payment_method_sorts_gateway_id(): bool {
		return false;
	}

	/**
	 * Both lanes return the same id sequence for every sort, in both directions.
	 */
	public function test_every_sort_returns_identical_id_sequences_on_both_lanes(): void {
		$orders = $this->create_sort_fixtures();
		$by_low = array( $orders['low']->get_id(), $orders['middle']->get_id(), $orders['high']->get_id() );

		foreach ( array( 'status', 'customer_id', 'payment_method', 'total' ) as $orderby ) {
			foreach ( array( 'asc', 'desc' ) as $order ) {
				$ids = $this->assert_lane_parity(
					array(
						'orderby' => $orderby,
						'order'   => $order,
					)
				);

				$this->assertCount( 3, $ids, "{$orderby} {$order} returned an unexpected number of orders" );
				if ( 'total' === $orderby ) {
					$this->assertEquals( 'asc' === $order ? $by_low : array_reverse( $by_low ), $ids, 'total_sort_returns_the_expected_sequence_on_both_lanes: ' . $order );
				}
			}
		}
	}

	/**
	 * A walk over every page returns each order once, however many orders tie on the sort.
	 */
	public function test_order_sort_every_page_walked_returns_each_order_once(): void {
		// Arrange: 30 orders that tie on everything; one of them has a refund.
		$ids = array();
		for ( $i = 0; $i < 30; $i++ ) {
			$ids[] = $this->create_paged_order( 'processing', 1, '10.00', 'cash', '2026-01-01T10:00:00' );
		}
		$refund = wc_create_refund(
			array(
				'order_id' => $ids[12],
				'amount'   => 1,
			)
		);
		$this->assertNotWPError( $refund );

		// Act.
		$failures = array();
		foreach ( array( 'status', 'customer_id', 'payment_method', 'total', 'date', 'id', 'modified', 'title', 'slug', 'include' ) as $orderby ) {
			foreach ( $this->walk_both_lanes( $orderby, 'include' === $orderby ? array( 'include' => $ids ) : array() ) as $walk => $walked ) {
				$distinct = \count( array_unique( $walked ) );
				sort( $walked );
				if ( $ids !== $walked ) {
					$failures[] = "{$walk}: {$distinct} different orders of 30, " . \count( $walked ) . ' rows';
				}
			}
		}

		// Assert.
		$this->assertSame( array(), $failures );
	}

	/**
	 * A filter changes which orders are walked, never how often each one comes back.
	 */
	public function test_order_sort_every_page_walked_with_filters_returns_each_order_once(): void {
		// Arrange: 30 orders that every filter matches, and two that every filter leaves out.
		$ids = array();
		for ( $i = 0; $i < 30; $i++ ) {
			$ids[] = $this->create_paged_order( 0 === $i % 3 ? 'completed' : 'processing', 1, '10.00', 'cash', '2026-01-01T10:00:00', 'PagingProbe' );
		}
		$others   = array( $this->create_paged_order( 'on-hold', 1, '10.00', 'cash', '2026-01-01T10:00:00', 'Other' ) );
		$others[] = $this->create_paged_order( 'on-hold', 1, '10.00', 'cash', '2026-01-01T10:00:00', 'Other' );
		$filters  = array(
			'search'             => array( 'search' => 'PagingProbe' ),
			'include and search' => array(
				'include' => $ids,
				'search'  => 'PagingProbe',
			),
			'exclude'            => array( 'exclude' => $others ),
			'two statuses'       => array( 'status' => array( 'processing', 'completed' ) ),
		);

		// Act.
		$failures = array();
		foreach ( array( 'title', 'slug', 'include', 'status', 'customer_id', 'payment_method', 'total' ) as $orderby ) {
			foreach ( $filters as $filter => $query ) {
				foreach ( $this->walk_both_lanes( $orderby, $query ) as $walk => $walked ) {
					$distinct = \count( array_unique( $walked ) );
					sort( $walked );
					if ( $ids !== $walked ) {
						$failures[] = "{$walk}, {$filter}: {$distinct} different orders of 30, " . \count( $walked ) . ' rows';
					}
				}
			}
		}

		// Assert.
		$this->assertSame( array(), $failures );
	}

	/**
	 * `title` and `slug` sort legacy orders by their own column first; HPOS has neither column.
	 */
	public function test_title_and_slug_sorts_keep_their_primary_order_then_ascending_id(): void {
		global $wpdb;

		// Arrange: two titles and two slugs, mixed over the ids; creation dates run against the ids.
		$ids    = array();
		$groups = array();
		for ( $i = 0; $i < 30; $i++ ) {
			$id    = $this->create_paged_order( 'processing', 1, '10.00', 'cash', sprintf( '2026-01-%02dT10:00:00', 30 - $i ) );
			$title = 0 === $i % 3 ? 'Alpha' : 'Bravo';
			$slug  = 0 === $i % 2 ? 'alpha' : 'bravo';
			if ( ! $this->payment_method_sorts_gateway_id() ) {
				$wpdb->update(
					$wpdb->posts,
					array(
						'post_title' => $title,
						'post_name'  => $slug,
					),
					array( 'ID' => $id )
				);
				clean_post_cache( $id );
			}
			$ids[]                        = $id;
			$groups['title'][ $title ][] = $id;
			$groups['slug'][ $slug ][]   = $id;
		}

		// Act.
		$failures = array();
		foreach ( $groups as $orderby => $group ) {
			ksort( $group );
			foreach ( $this->walk_both_lanes( $orderby ) as $walk => $walked ) {
				$expected = array_merge( ...array_values( 'asc' === substr( $walk, -3 ) ? $group : array_reverse( $group ) ) );
				if ( ( $this->payment_method_sorts_gateway_id() ? $ids : $expected ) !== $walked ) {
					$failures[] = "{$walk}: " . implode( ',', $walked );
				}
			}
		}

		// Assert.
		$this->assertSame( array(), $failures );
	}

	/**
	 * An `include` list that reaches WooCommerce still comes back in the list's own order.
	 */
	public function test_include_sort_keeps_the_order_of_a_forwarded_list(): void {
		$ids = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$ids[] = $this->create_paged_order( 'processing', 1, '10.00', 'cash', '2026-01-01T10:00:00' );
		}
		$list = array( $ids[3], $ids[0], $ids[4], $ids[1] );

		foreach ( array( 'asc', 'desc' ) as $order ) {
			$query = array(
				'orderby' => 'include',
				'order'   => $order,
				'include' => $list,
			);
			$this->assertSame( $list, $this->isolated_lane_order_ids( '/wcpos/v2/orders', $query ), "include {$order}" );
		}
	}

	/**
	 * Orders with the same sort value follow ascending id, whichever way the sort runs.
	 */
	public function test_order_sort_equal_values_follow_ascending_id(): void {
		// Arrange: two values per sort, mixed over the ids; creation dates run against the ids.
		$low  = array();
		$high = array();
		for ( $i = 0; $i < 30; $i++ ) {
			$date = sprintf( '2026-01-%02dT10:00:00', 30 - $i );
			if ( 0 === $i % 3 ) {
				$low[] = $this->create_paged_order( 'completed', 1, '9.00', 'alpha', $date );
			} else {
				$high[] = $this->create_paged_order( 'on-hold', 2, '10.00', 'bravo', $date );
			}
		}

		// Act.
		$failures = array();
		foreach ( array( 'status', 'customer_id', 'payment_method', 'total' ) as $orderby ) {
			foreach ( $this->walk_both_lanes( $orderby ) as $walk => $walked ) {
				$expected = 'asc' === substr( $walk, -3 ) ? array_merge( $low, $high ) : array_merge( $high, $low );
				if ( $expected !== $walked ) {
					$failures[] = "{$walk}: " . implode( ',', $walked );
				}
			}
		}

		// Assert.
		$this->assertSame( array(), $failures );
	}

	/**
	 * BEHAVIOUR DELTA (v2 lane): `payment_method` now sorts v1's per-storage column.
	 *
	 * `wcpos/v1` sorts the HPOS `payment_method` COLUMN (the gateway id, e.g. `alpha`) and
	 * the legacy `_payment_method_title` META (the merchant-visible title). The v2 proxy
	 * used to mirror `payment_method_title` on HPOS, so the two lanes disagreed. Slice 1
	 * pins the proxy to v1's behaviour verbatim, which CHANGES the v2 HPOS result. The
	 * fixtures deliberately give each order a gateway id and a title that sort the other
	 * way, so a regression to `payment_method_title` fails here.
	 */
	public function test_payment_method_sort_uses_the_per_storage_column_on_both_lanes(): void {
		$orders = $this->create_sort_fixtures();

		$expected = $this->payment_method_sorts_gateway_id()
			// HPOS: gateway ids are alpha < bravo < charlie.
			? array( $orders['high']->get_id(), $orders['middle']->get_id(), $orders['low']->get_id() )
			// Legacy: titles are Alpha < Bravo < Charlie.
			: array( $orders['low']->get_id(), $orders['middle']->get_id(), $orders['high']->get_id() );

		$this->assertEquals(
			$expected,
			$this->assert_lane_parity(
				array(
					'orderby' => 'payment_method',
					'order'   => 'asc',
				)
			)
		);
	}

	/**
	 * BEHAVIOUR DELTA (v2 lane): the sort direction is derived exactly as v1 derives it.
	 *
	 * The proxy used to compute its own direction from the raw outer query params —
	 * `asc` or, for anything else INCLUDING an absent param, `DESC`. It now takes the
	 * direction from the query WooCommerce built (whose `order` carries wc/v3's own
	 * schema default), with v1's `ASC` as the terminal fallback. That makes a request
	 * with no `order` param resolve identically on both lanes instead of each lane
	 * defaulting on its own.
	 */
	public function test_absent_order_param_resolves_identically_on_both_lanes(): void {
		$orders   = $this->create_sort_fixtures();
		$by_total = array( $orders['low']->get_id(), $orders['middle']->get_id(), $orders['high']->get_id() );

		$this->assertEquals(
			array_reverse( $by_total ),
			$this->assert_lane_parity( array( 'orderby' => 'total' ) )
		);
		$this->assert_lane_parity( array( 'orderby' => 'status' ) );
		$this->assert_lane_parity( array( 'orderby' => 'customer_id' ) );
		$this->assert_lane_parity( array( 'orderby' => 'payment_method' ) );
	}

	/**
	 * The POS cashier filter narrows identically on both lanes.
	 */
	public function test_pos_cashier_filter_matches_on_both_lanes(): void {
		$cashier_id = $this->factory->user->create( array( 'role' => 'administrator' ) );

		$matching = OrderHelper::create_order();
		$matching->update_meta_data( '_pos_user', (string) $cashier_id );
		$matching->save();

		$other = OrderHelper::create_order();
		$other->update_meta_data( '_pos_user', '999999' );
		$other->save();

		$this->assertEquals(
			array( $matching->get_id() ),
			$this->assert_lane_parity( array( 'pos_cashier' => $cashier_id ) )
		);
	}

	/**
	 * The POS store filter narrows identically on both lanes.
	 */
	public function test_pos_store_filter_matches_on_both_lanes(): void {
		$matching = OrderHelper::create_order();
		$matching->update_meta_data( '_pos_store', '314159' );
		$matching->save();

		$other = OrderHelper::create_order();
		$other->update_meta_data( '_pos_store', '271828' );
		$other->save();

		$this->assertEquals(
			array( $matching->get_id() ),
			$this->assert_lane_parity( array( 'pos_store' => 314159 ) )
		);
	}

	/**
	 * Sale-day bounds select corrected instants, not the later creation date.
	 *
	 * @dataProvider sale_day_range_cases
	 * @param array $query Request filters.
	 * @param array $expected_keys Matching fixture names.
	 */
	public function test_sale_day_range_returns_matching_orders( array $query, array $expected_keys ): void {
		$ids = $this->create_sale_day_fixtures();
		$actual = $this->isolated_lane_order_ids(
			'/wcpos/v2/orders',
			$query + array(
				'orderby' => 'id',
				'order' => 'asc',
				'per_page' => 100,
			)
		);

		$this->assertSame( array_map( static fn( $key ) => $ids[ $key ], $expected_keys ), $actual );
	}

	/**
	 * Inclusive and one-sided bounds, with existing filters still intersecting.
	 *
	 * @return array
	 */
	public static function sale_day_range_cases(): array {
		return array(
			'both inclusive' => array(
				array(
					'pos_sale_day_after' => '1700697600',
					'pos_sale_day_before' => '1700783999',
				),
				array( 'lower', 'middle', 'upper' ),
			),
			'after only' => array( array( 'pos_sale_day_after' => 1700697600 ), array( 'lower', 'middle', 'upper', 'after' ) ),
			'before only' => array( array( 'pos_sale_day_before' => 1700783999 ), array( 'before', 'lower', 'middle', 'upper' ) ),
			'equal bounds' => array(
				array(
					'pos_sale_day_after' => 1700740800,
					'pos_sale_day_before' => 1700740800,
				),
				array( 'middle' ),
			),
			'store intersection' => array(
				array(
					'pos_sale_day_after' => 1700697600,
					'pos_sale_day_before' => 1700783999,
					'pos_store' => 2,
				),
				array( 'middle' ),
			),
			'creation date still intersects' => array(
				array(
					'pos_sale_day_after' => 1700697600,
					'before' => '2023-11-23T23:59:59',
				),
				array(),
			),
			'invalid after is absent' => array(
				array(
					'pos_sale_day_after' => 'not-a-number',
					'pos_sale_day_before' => 1700697600,
				),
				array( 'before', 'lower' ),
			),
			'invalid before is absent' => array(
				array(
					'pos_sale_day_after' => 1700783999,
					'pos_sale_day_before' => '0 OR 1=1',
				),
				array( 'upper', 'after' ),
			),
			'negative bounds are absent' => array(
				array(
					'pos_sale_day_after' => -1,
					'pos_sale_day_before' => '-1',
				),
				array( 'before', 'lower', 'middle', 'upper', 'after', 'missing' ),
			),
		);
	}

	/** Numeric ordering must not treat the string '9' as greater than '100'. */
	public function test_sale_day_range_compares_meta_numerically(): void {
		$ids = array();
		foreach ( array( '0', '9', '100' ) as $timestamp ) {
			$order = OrderHelper::create_order();
			$order->update_meta_data( '_wcpos_sale_day_at', $timestamp );
			$order->save();
			$ids[] = $order->get_id();
		}

		$this->assertSame( array( $ids[2] ), $this->isolated_lane_order_ids( '/wcpos/v2/orders', array( 'pos_sale_day_after' => 10 ) ) );
		$this->assertSame( array( $ids[0] ), $this->isolated_lane_order_ids( '/wcpos/v2/orders', array( 'pos_sale_day_before' => 0 ) ) );
	}

	/** The frozen lane neither advertises nor applies sale-day parameters. */
	public function test_v1_sale_day_range_is_not_supported(): void {
		$ids = $this->create_sale_day_fixtures();
		$params = \WCPOS\WooCommercePOS\Sync\Collection_Rules::collection_params( 'orders' );
		$this->assertArrayNotHasKey( 'pos_sale_day_after', $params );
		$this->assertArrayNotHasKey( 'pos_sale_day_before', $params );
		$this->assertSame(
			array_values( $ids ),
			$this->isolated_lane_order_ids(
				'/wcpos/v1/orders',
				array(
					'pos_sale_day_after' => 1700697600,
					'pos_sale_day_before' => 1700783999,
					'orderby' => 'id',
					'order' => 'asc',
				)
			)
		);
	}

	/**
	 * Orders created on November 24, with corrected instants around November 23 UTC.
	 *
	 * @return array<string, int>
	 */
	private function create_sale_day_fixtures(): array {
		$ids = array();
		foreach ( array(
			'before' => '1700697599',
			'lower' => '1700697600',
			'middle' => '1700740800',
			'upper' => '1700783999',
			'after' => '1700784000',
			'missing' => null,
		) as $key => $timestamp ) {
			$order = OrderHelper::create_order();
			$order->set_date_created( '2023-11-24T12:00:00+00:00' );
			$order->update_meta_data( '_pos_store', 'middle' === $key ? '2' : '1' );
			if ( null !== $timestamp ) {
				$order->update_meta_data( '_wcpos_sale_day_at', $timestamp );
			}
			$order->save();
			$ids[ $key ] = $order->get_id();
		}
		return $ids;
	}

	/**
	 * Order reads unwind every scoped query callback on both lanes.
	 */
	public function test_order_reads_on_both_lanes_leave_no_query_callbacks_installed(): void {
		// Arrange.
		$orders = $this->create_sort_fixtures();
		$ids    = array( $orders['low']->get_id(), $orders['middle']->get_id(), $orders['high']->get_id() );
		$before = $this->query_hook_counts();

		// Act / Assert: no hook snapshot is restored between dispatches.
		$this->lane_order_ids(
			'/wcpos/v1/orders',
			array(
				'wcpos_include' => $ids,
				'orderby'       => 'status',
				'order'         => 'asc',
			)
		);
		$this->assertSame( $before, $this->query_hook_counts() );
		$this->lane_order_ids(
			'/wcpos/v2/orders',
			array(
				'orderby'     => 'status',
				'order'       => 'asc',
				'pos_cashier' => 123,
			)
		);
		$this->assertSame( $before, $this->query_hook_counts() );
		$this->lane_order_ids( '/wcpos/v2/orders', array( 'orderby' => 'title' ) );
		$this->assertSame( $before, $this->query_hook_counts(), 'a title read left a hook behind' );
	}

	/**
	 * An order id set must not narrow the nested refund lookup on either lane.
	 */
	public function test_id_set_read_keeps_each_orders_refunds_on_both_lanes(): void {
		// Arrange.
		$order = OrderHelper::create_order();
		$order->set_billing_last_name( 'RefundLaneProbe' );
		$this->scrub_numeric_address_fields( $order );
		// The helper order carries no total, and a refund must fit inside one.
		$order->set_total( '10.00' );
		$id     = $order->save();
		$refund = wc_create_refund(
			array(
				'order_id' => $id,
				'amount'   => 1,
				'reason'   => 'Refund lane probe',
			)
		);
		$this->assertNotWPError( $refund );
		wp_cache_flush();

		// Act.
		$direct = $this->lane_rows( '/wcpos/v1/orders', array( 'wcpos_include' => array( $id ) ) );
		wp_cache_flush();
		$proxy = $this->lane_rows(
			'/wcpos/v2/orders',
			array(
				'include' => (string) $id,
				'search'  => 'RefundLaneProbe',
			)
		);

		// Assert.
		foreach ( array( $direct, $proxy ) as $rows ) {
			$this->assertCount( 1, $rows );
			$this->assertSame( $id, $rows[0]['id'] );
			$this->assertSame( array( $refund->get_id() ), array_map( 'intval', wp_list_pluck( $rows[0]['refunds'], 'id' ) ) );
		}
	}

	/**
	 * Count query callbacks across every priority, including absent hooks as zero.
	 *
	 * @return array<string, int>
	 */
	private function query_hook_counts(): array {
		$counts = array();
		foreach ( array( 'posts_where', 'posts_orderby', 'posts_clauses', 'woocommerce_orders_table_query_clauses', 'woocommerce_rest_shop_order_object_query' ) as $hook ) {
			$counts[ $hook ] = 0;
			foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks ?? array() as $callbacks ) {
				$counts[ $hook ] += \count( $callbacks );
			}
		}
		return $counts;
	}

	/**
	 * Dispatch the same logical query down both lanes and assert the sequences match.
	 *
	 * @param array $query Query params, shared by both lanes.
	 *
	 * @return int[] The agreed id sequence.
	 */
	private function assert_lane_parity( array $query ): array {
		$query['per_page'] = 100;

		$direct = $this->isolated_lane_order_ids( '/wcpos/v1/orders', $query );
		$proxy  = $this->isolated_lane_order_ids( '/wcpos/v2/orders', $query );

		$this->assertEquals( $direct, $proxy, 'Read Lane divergence for ' . wp_json_encode( $query ) );

		return $direct;
	}

	/**
	 * Walk every page of one sort, on both lanes and in both directions.
	 *
	 * @param string $orderby Sort name.
	 * @param array  $query   Extra query params.
	 *
	 * @return array<string, int[]> "route orderby order" => the ids, in the order received.
	 */
	private function walk_both_lanes( string $orderby, array $query = array() ): array {
		$walks = array();
		foreach ( array( '/wcpos/v1/orders', '/wcpos/v2/orders' ) as $route ) {
			foreach ( array( 'asc', 'desc' ) as $order ) {
				$ids  = array();
				$page = 1;
				do {
					$rows = $this->isolated_lane_order_ids(
						$route,
						$query + array(
							'orderby'  => $orderby,
							'order'    => $order,
							'per_page' => 7,
							'page'     => $page,
						)
					);
					$ids  = array_merge( $ids, $rows );
					$full = 7 === \count( $rows );
				} while ( $full && ++$page <= 10 );
				$walks[ "{$route} {$orderby} {$order}" ] = $ids;
			}
		}

		return $walks;
	}

	/**
	 * Create one order for the paging tests.
	 *
	 * @param string $status      Order status.
	 * @param int    $customer_id Customer id.
	 * @param string $total       Order total.
	 * @param string $method      Payment method id, also used as its title.
	 * @param string $date        Creation date.
	 * @param string $last_name   Billing last name, for the search cases.
	 *
	 * @return int
	 */
	private function create_paged_order( string $status, int $customer_id, string $total, string $method, string $date, string $last_name = '' ): int {
		$order = new WC_Order();
		$order->set_status( $status );
		$order->set_customer_id( $customer_id );
		$order->set_total( $total );
		$order->set_payment_method( $method );
		$order->set_payment_method_title( $method );
		$order->set_date_created( $date );
		$order->set_billing_last_name( $last_name );

		return $order->save();
	}

	/**
	 * Dispatch one lane without carrying its persistent hooks into the other lane.
	 *
	 * @param string $route Route to dispatch.
	 * @param array  $query Query params.
	 *
	 * @return int[]
	 */
	private function isolated_lane_order_ids( string $route, array $query ): array {
		$filter_snapshot = array();
		foreach ( $GLOBALS['wp_filter'] as $hook => $callbacks ) {
			$filter_snapshot[ $hook ] = clone $callbacks;
		}

		try {
			return $this->lane_order_ids( $route, $query );
		} finally {
			$GLOBALS['wp_filter'] = $filter_snapshot; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the test's hook snapshot between independent REST requests.
		}
	}

	/**
	 * Dispatch one lane and return its order ids.
	 *
	 * @param string $route Route to dispatch.
	 * @param array  $query Query params.
	 *
	 * @return int[]
	 */
	private function lane_order_ids( string $route, array $query ): array {
		return array_map( 'intval', wp_list_pluck( $this->lane_rows( $route, $query ), 'id' ) );
	}

	/**
	 * Dispatch one lane and return its response rows without restoring hooks.
	 *
	 * @param string $route Route to dispatch.
	 * @param array  $query Query params.
	 * @return array
	 */
	private function lane_rows( string $route, array $query ): array {
		$request = $this->wp_rest_get_request( $route );
		$request->set_query_params( $query );

		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status(), "{$route} did not return 200" );

		return $response->get_data();
	}

	/**
	 * Three orders that sort differently under every declared sort.
	 *
	 * @return array<string, WC_Order>
	 */
	private function create_sort_fixtures(): array {
		$customers = array(
			CustomerHelper::create_customer(),
			CustomerHelper::create_customer(),
			CustomerHelper::create_customer(),
		);

		$specs = array(
			// Key => status, total, gateway id, payment title.
			'low'    => array( 'completed', 9.99, 'charlie', 'Alpha' ),
			'middle' => array( 'on-hold', 100.00, 'bravo', 'Bravo' ),
			'high'   => array( 'pending', 1000.00, 'alpha', 'Charlie' ),
		);

		$orders = array();
		$index  = 0;
		foreach ( $specs as $key => $spec ) {
			$order = OrderHelper::create_order(
				array(
					'status'      => $spec[0],
					'total'       => $spec[1],
					'customer_id' => $customers[ $index ]->get_id(),
				)
			);
			$order->set_payment_method( $spec[2] );
			$order->set_payment_method_title( $spec[3] );
			$this->scrub_numeric_address_fields( $order );
			$order->save();

			$orders[ $key ] = $order;
			++$index;
		}

		return $orders;
	}

	/**
	 * Blank the numeric address fields so an id search can never collide with them.
	 *
	 * @param WC_Order $order Order to scrub.
	 */
	private function scrub_numeric_address_fields( $order ): void {
		$order->set_billing_postcode( '' );
		$order->set_billing_phone( '' );
		$order->set_shipping_postcode( '' );
	}
}
