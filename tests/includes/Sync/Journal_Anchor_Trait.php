<?php
/**
 * An old journal row ahead of a case's own rows.
 *
 * @package WCPOS\WooCommercePOS\Tests\Sync
 */

namespace WCPOS\WooCommercePOS\Tests\Sync;

use WCPOS\WooCommercePOS\Sync\Sync_Journal;

/**
 * The sequence-log streams hold back at a young missing sequence number. A test's rows start after the
 * numbers earlier, rolled-back cases used (AUTO_INCREMENT is not rolled back), which reads as a young gap
 * before a case's first row. An hour-old row of a type no catalogue stream serves takes the number just
 * before them, so the case's rows follow a present row, as they do on a live journal.
 */
trait Journal_Anchor_Trait {
	/** Insert the anchor row. */
	protected function anchor_journal(): void {
		global $wpdb;
		$stamp = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
		$wpdb->insert(
			( new Sync_Journal() )->table_name(),
			array(
				'object_type'  => 'order',
				'object_id'    => 0,
				'modified_gmt' => $stamp,
				'created_gmt'  => $stamp,
			)
		);
	}
}
