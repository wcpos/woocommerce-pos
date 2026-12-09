<?php
/**
 * Order payment locking tests.
 *
 * @package WCPOS\WooCommercePOS\Tests\Payments\Contract
 */
namespace WCPOS\WooCommercePOS\Tests\Payments\Contract;

use WCPOS\WooCommercePOS\Payments\Contract\Order_Lock;

class Test_Order_Lock extends \WP_UnitTestCase {
	// Synthetic IDs stay above real order fixtures, including the full CI suite.
	public function test_lock_is_reentrant_and_released_after_nested_callback(): void {
		$lock = Order_Lock::instance();
		$result = $lock->with_lock( 10000123, function () use ( $lock ) {
			return $lock->with_lock( 10000123, static function () { return 'nested'; } );
		} );
		$this->assertSame( 'nested', $result );
		$this->assertSame( 'released', ( new Order_Lock() )->with_lock( 10000123, static function () { return 'released'; } ) );
	}

	public function test_second_object_cannot_acquire_held_lock(): void {
		$first = new Order_Lock();
		$this->assertTrue( $first->acquire( 10000123 ) );
		try {
			$result = ( new Order_Lock() )->with_lock( 10000123, function () { $this->fail( 'Contending callback ran.' ); } );
			$this->assertSame( 'wcpos_payment_locked', $result->get_error_code() );
			$this->assertSame( array( 'status' => 409, 'retry_after' => 1 ), $result->get_error_data() );
		} finally {
			$first->release( 10000123 );
		}
	}

	public function test_callback_exception_releases_lock(): void {
		try {
			Order_Lock::instance()->with_lock( 10000123, static function () { throw new \RuntimeException( 'test' ); } );
		} catch ( \RuntimeException $exception ) {
			$this->assertSame( 'test', $exception->getMessage() );
		}
		$this->assertTrue( ( new Order_Lock() )->with_lock( 10000123, static function () { return true; } ) );
	}

	public function test_every_lock_uses_the_option_lease_where_the_server_cannot_hold_two(): void {
		global $wpdb;
		$filter = '__return_false';
		add_filter( 'wcpos_order_lock_supports_multiple_locks', $filter );
		$reflection = new \ReflectionProperty( Order_Lock::class, 'multi_lock' );
		wcpos_tests_reflection_access( $reflection );
		$reflection->setValue( null, null );
		$outer = new Order_Lock();
		$inner = new Order_Lock();
		try {
			$this->assertTrue( $outer->acquire( 10000501 ) );
			$this->assertTrue( $inner->acquire( 10000502 ) );
			// One driver per server: BOTH locks are option leases, so a top-level caller and
			// a nested one on the same name contend through the same row, and neither
			// touches GET_LOCK (which would release the other's lock on this server).
			$this->assertNotEmpty( get_option( 'wcpos_payment_lock_10000501' ) );
			$this->assertNotEmpty( get_option( 'wcpos_payment_lock_10000502' ) );
			$this->assertSame( '1', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', sprintf( 'wcpos_order_%d_%d', 10000501, get_current_blog_id() ) ) ) );
			$this->assertSame( 'wcpos_payment_locked', ( new Order_Lock() )->with_lock( 10000501, static function () { return 'ran'; } )->get_error_code() );
		} finally {
			$inner->release( 10000502 );
			$outer->release( 10000501 );
			remove_filter( 'wcpos_order_lock_supports_multiple_locks', $filter );
			$reflection->setValue( null, null );
		}
		$this->assertFalse( get_option( 'wcpos_payment_lock_10000502' ) );
		$this->assertFalse( get_option( 'wcpos_payment_lock_10000501' ) );
	}

	public function test_option_fallback_takes_stale_lease_and_preserves_new_owner_on_release(): void {
		$filter = static function ( $sql ) {
			return 0 === strpos( $sql, 'SELECT GET_LOCK(' ) ? 'SELECT NULL' : $sql;
		};
		add_filter( 'query', $filter );
		$name = 'wcpos_payment_lock_10000123';
		add_option( $name, 'old|' . ( time() - 301 ), '', 'no' );
		$lock = new Order_Lock();
		try {
			$this->assertTrue( $lock->acquire( 10000123 ) );
			$this->assertStringNotContainsString( 'old|', get_option( $name ) );
			update_option( $name, 'replacement|' . time(), false );
			$owner = get_option( $name );
			$lock->release( 10000123 );
			$this->assertSame( $owner, get_option( $name ) );
		} finally {
			$lock->release( 10000123 );
			delete_option( $name );
			remove_filter( 'query', $filter );
		}
	}
	public function test_option_fallback_does_not_overwrite_competing_insert(): void {
		global $wpdb;
		$name = 'wcpos_payment_lock_10000124';
		$competitor = 'competitor|' . time();
		$inserted = false;
		$filter = static function ( $sql ) use ( $wpdb, $name, $competitor, &$inserted ) {
			if ( 0 === strpos( $sql, 'SELECT GET_LOCK(' ) ) {
				return 'SELECT NULL';
			}
			if ( ! $inserted && 0 === strpos( $sql, 'INSERT' ) && false !== strpos( $sql, $name ) ) {
				// Another request inserts after add_option's absence check, before its SQL.
				$inserted = true;
				$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)", $name, $competitor, 'no' ) );
			}
			return $sql;
		};
		add_filter( 'query', $filter );
		$lock = new Order_Lock();
		try {
			$this->assertFalse( $lock->acquire( 10000124 ) );
			$this->assertSame( $competitor, $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ) );
		} finally {
			$lock->release( 10000124 );
			delete_option( $name );
			remove_filter( 'query', $filter );
		}
	}

	public function test_acquire_wait_seconds_sent_to_get_lock_and_zero_fails_at_once(): void {
		// Arrange.
		$name     = sprintf( 'wcpos_order_%d_%d', 10000125, get_current_blog_id() );
		$requests = array();
		$trace    = static function ( $sql ) use ( &$requests ) {
			if ( 0 === strpos( $sql, 'SELECT GET_LOCK(' ) ) {
				$requests[] = $sql;
			}
			return $sql;
		};
		$contender = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock      = new Order_Lock();

		try {
			// Act: the default wait, then none.
			add_filter( 'query', $trace );
			try {
				$this->assertTrue( $lock->acquire( 10000125 ) );
				$lock->release( 10000125 );
				$this->assertTrue( $lock->acquire( 10000125, 0 ) );
				$lock->release( 10000125 );
			} finally {
				remove_filter( 'query', $trace );
			}
			$this->assertSame( '1', (string) $contender->get_var( $contender->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) );
			$started = microtime( true );
			$busy    = $lock->acquire( 10000125, 0 );
			$elapsed = microtime( true ) - $started;

			// Assert.
			$this->assertSame( array( "SELECT GET_LOCK('" . $name . "', 5)", "SELECT GET_LOCK('" . $name . "', 0)" ), $requests );
			$this->assertFalse( $busy );
			$this->assertLessThan( 1.0, $elapsed );
		} finally {
			$contender->get_var( $contender->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			$contender->close();
		}
	}
}
