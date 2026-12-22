<?php
/**
 * Closure fixtures.
 *
 * @package WCPOS\WooCommercePOS\Tests\Services
 */

namespace WCPOS\WooCommercePOS\Tests\Services;

use WCPOS\WooCommercePOS\Services\Register_Session_Store;
use WCPOS\WooCommercePOS\Services\Fiscal_Record_Store;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Tests\Helpers\Ledger_Seed;

/** Real database fixtures, including cleanup of committed transactions. */
trait Closure_Test_Fixture {
	use Register_Fixture;

	/** Fixture register IDs.
	 *
	 * @var array
	 */
	private $closure_registers = array();

	/** Remove committed fixture rows. */
	public function tearDown(): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- PHPUnit lifecycle method supplied by the trait.
		parent::tearDown();
		global $wpdb;
		foreach ( $this->closure_registers as $id ) {
			// Movements live on the session rows, so they go with them.
			foreach ( array( new Register_Session_Store(), new Fiscal_Record_Store() ) as $store ) {
				$wpdb->delete( $store->table_name(), array( 'register_id' => $id ) );
			}
		}
		$this->delete_committed_orders();
		$wpdb->query( 'COMMIT' );
		// The fixtures COMMIT mid-test, which also commits whatever a test did to the site clock
		// (several users set `timezone_string` in setUp); the parent rollback cannot undo it and
		// America/New_York leaked into later shard-mates (the coupon `modified_after` polls, PHP
		// Tests shard 4 on #2294). Restore the clock after the commit so the restore is durable.
		update_option( 'timezone_string', '' );
		update_option( 'gmt_offset', 0 );
	}

	/**
	 * Delete the orders a fixture COMMIT made durable, with their WooCommerce rows.
	 *
	 * Runs after the framework's rollback, so every order still stored was committed. WordPress's
	 * end-of-class cleanup deletes the order posts but not WooCommerce's tables, and the next
	 * PHPUnit process recreates wp_posts from id 1: a new order then inherits the old items.
	 * Plain SQL, so no order-delete hook writes anything of its own.
	 */
	private function delete_committed_orders(): void {
		global $wpdb;
		$ids = array_map(
			'intval',
			array_merge(
				$wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ( 'shop_order', 'shop_order_refund', 'shop_order_placehold' )" ),
				$wpdb->get_col( "SELECT id FROM {$wpdb->prefix}wc_orders" )
			)
		);
		if ( ! $ids ) {
			return;
		}
		$in = implode( ',', array_unique( $ids ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer ids from intval() and fixed table names.
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_order_itemmeta WHERE order_item_id IN ( SELECT order_item_id FROM {$wpdb->prefix}woocommerce_order_items WHERE order_id IN ( $in ) )" );
		$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ( $in )" );
		$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE ID IN ( $in )" );
		$tables = array(
			'woocommerce_order_items'   => 'order_id',
			'wc_orders'                 => 'id',
			'wc_orders_meta'            => 'order_id',
			'wc_order_addresses'        => 'order_id',
			'wc_order_operational_data' => 'order_id',
			'wc_order_stats'            => 'order_id',
			'wc_order_product_lookup'   => 'order_id',
			'wc_order_tax_lookup'       => 'order_id',
			'wc_order_coupon_lookup'    => 'order_id',
		);
		foreach ( $tables as $table => $column ) {
			$wpdb->query( "DELETE FROM {$wpdb->prefix}{$table} WHERE {$column} IN ( $in )" );
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** Create a session; without a register, a new one in the in-memory repository.
	 *
	 * @param string|null $register_id Existing register.
	 * @param string      $status Desired state.
	 */
	private function closure_session( ?string $register_id = null, string $status = 'counting' ): array {
		if ( null === $register_id ) {
			$this->use_multi_register_repository();
			$register_id = $this->create_register(
				array(
					'name' => 'Closure fixture',
					'store_id' => 456,
				)
			)['id'];
			$this->closure_registers[] = $register_id;
		}
		$store = new Register_Session_Store();
		$session = $store->create(
			array(
				'id' => wp_generate_uuid4(),
				'register_id' => $register_id,
				'store_id' => 456,
				'opened_at_gmt' => '2026-09-11 08:00:00',
				'opened_by' => get_current_user_id(),
				'expected_float' => null,
				'counted_float' => '100',
			)
		);
		if ( 'open' !== $status ) {
			$session = $store->transition(
				$session,
				array(
					'status' => 'counting',
					'counting_started_at_gmt' => '2026-09-11 11:00:00',
				)
			);
		}
		if ( 'closed' === $status ) {
			$session = $store->transition(
				$session,
				array(
					'status' => 'closed',
					'closed_by' => get_current_user_id(),
					'closed_at_gmt' => '2026-09-11 12:00:00',
					'counted' => array( 'cash' => '100' ),
				)
			);
		}
		return $session;
	}

	/** Build a closure submission.
	 *
	 * @param array $session Session row.
	 * @param int   $number Closure number.
	 */
	private function closure_fields( array $session, int $number = 1 ): array {
		return array(
			'id' => wp_generate_uuid4(),
			'session_id' => $session['id'],
			'number' => $number,
			'opened_at_gmt' => $session['opened_at_gmt'],
			'closed_at_gmt' => '2026-09-11 12:00:00',
			'till_expected' => array( 'cash' => '100.0000' ),
			'counted' => array( 'cash' => '101.0000' ),
			'period_sales_total' => '0.0000',
			'period_refunds_total' => '0.0000',
			'perpetual_sales_total' => '0.0000',
			'perpetual_refunds_total' => '0.0000',
			'unsynced_count' => 0,
			'unsynced_total' => '0.0000',
			'first_sale_counter' => null,
			'last_sale_counter' => null,
			'software_version' => 'fixture',
			'printed_at_gmt' => null,
			'breakdowns' => array( 'transaction_count' => 0 ),
		);
	}

	/** Seed captured sales, refund forms and excluded rows.
	 * The order is paid but has no completion history.
	 *
	 * @param array $session Session row.
	 */
	private function closure_ledger( array $session ): \WC_Order {
		$order = new \WC_Order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_total( '1000' );
		$order->update_meta_data( '_wcpos_session', $session['id'] );
		$order->update_meta_data( '_wcpos_register', $session['register_id'] );
		$order->set_date_paid( time() );
		$order->save();
		$base = array(
			'method_id' => 'pos_cash',
			'kind' => 'cash',
			'status' => 'captured',
			'session_id' => $session['id'],
		);
		$rows = array();
		foreach ( array(
			array(
				'amount' => '50',
				// The ledger records refunds on the captured row's refunded_amount.
				'refunded_amount' => '10',
			),
			array(
				'amount' => '30',
				'method_id' => 'pos_card',
				'kind' => 'card',
			),
			array(
				'amount' => '999',
				'status' => 'pending',
			),
			array(
				'amount' => '999',
				'session_id' => wp_generate_uuid4(),
				// Another session's earlier payment, so this session took the last one.
				'created_at_gmt' => '2026-09-11T09:00:00Z',
			),
		) as $fields ) {
			$rows[] = array_merge( $base, $fields, array( 'id' => wp_generate_uuid4() ) );
		}
		Ledger_Seed::rows( $order, $rows, false );
		return $order;
	}
}
