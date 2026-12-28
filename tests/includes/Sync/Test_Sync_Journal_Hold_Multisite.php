<?php
/**
 * A journal row held during an order update lands on the site it was written for.
 *
 * @package WCPOS\WooCommercePOS\Tests\Sync
 */

namespace WCPOS\WooCommercePOS\Tests\Sync;

use WCPOS\WooCommercePOS\Sync\Sync_Journal;
use WP_UnitTestCase;

/**
 * Held journal rows on a network.
 *
 * @group multisite
 * @expectedDeprecated wpmu_new_blog
 * @covers \WCPOS\WooCommercePOS\Sync\Sync_Journal
 */
class Test_Sync_Journal_Hold_Multisite extends WP_UnitTestCase {
	/**
	 * Site created by the test.
	 *
	 * @var int
	 */
	private $site_id = 0;

	/**
	 * Journal table created for that site.
	 *
	 * @var string
	 */
	private $table = '';

	/** Real DDL commits fixtures; clean them after WordPress rolls back the test. */
	public function tearDown(): void {
		parent::tearDown();
		global $wpdb;
		if ( '' !== $this->table ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$this->table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixture site table name.
		}
		if ( $this->site_id ) {
			wpmu_delete_blog( $this->site_id, true );
		}
	}

	/** Code that switches site during the update records for the switched site; release() keeps that site. */
	public function test_a_held_row_lands_on_the_site_it_was_written_for(): void {
		global $wpdb;
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs a network: run with .phpunit.multisite.xml.dist.' );
		}
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->site_id = self::factory()->blog->create();
		$journal       = new Sync_Journal();
		$main_table    = $journal->table_name();
		$main_head = (int) $wpdb->get_var( "SELECT COALESCE( MAX( sequence ), 0 ) FROM {$main_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Internal table name.
		switch_to_blog( $this->site_id );
		try {
			$this->table = $journal->table_name();
			$journal->install();
		} finally {
			restore_current_blog();
		}

		Sync_Journal::hold();
		switch_to_blog( $this->site_id );
		try {
			$journal->record( 'product', 777, false );
		} finally {
			restore_current_blog();
		}
		Sync_Journal::release( true );

		$this->assertNotSame( $main_table, $this->table );
		$this->assertSame( '1', (string) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->table} WHERE object_type = 'product' AND object_id = 777" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixture site table name.
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$main_table} WHERE object_id = 777 AND sequence > %d", $main_head ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Internal table name.
	}
}
