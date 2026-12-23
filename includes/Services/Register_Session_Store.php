<?php
/**
 * Register session storage.
 *
 * @package WCPOS\WooCommercePOS\Services
 */

namespace WCPOS\WooCommercePOS\Services;

use WCPOS\WooCommercePOS\Logger;

/** Owns sessions independently of WooCommerce order storage. */
final class Register_Session_Store {
	public const TABLE = 'wcpos_register_sessions';

	use Owned_Table;

	/**
	 * Columns a session read returns. The closure columns (number, printed_number,
	 * print_count, last_printed_at_gmt, closure) are report-only figures served by
	 * Closure_Store, and the movements array is read only through Cash_Movement_Store,
	 * so a session route never selects them.
	 */
	private const COLUMNS = 'id, register_id, store_id, status, opened_at_gmt, business_day, opened_by, expected_float, counted_float, opening_variance, counting_started_at_gmt, counting_by, float_source, carried_from_closure_id, joined_session_id, closed_at_gmt, closed_by, approved_by, approved_counted, approved_expected, counted, closure_id, created_at_gmt';

	/** Build the schema.
	 *
	 * @param string $table_name Table.
	 * @param string $charset_collate Collation.
	 */
	public function schema_sql( string $table_name, string $charset_collate = '' ): string {
		return "CREATE TABLE {$table_name} (
			id CHAR(36) NOT NULL,
			register_id CHAR(36) NOT NULL,
			store_id BIGINT NULL,
			status VARCHAR(16) NOT NULL,
			opened_at_gmt DATETIME NOT NULL,
			business_day CHAR(10) NULL,
			opened_by BIGINT NOT NULL,
			expected_float DECIMAL(19,4) NULL,
			counted_float DECIMAL(19,4) NOT NULL,
			opening_variance DECIMAL(19,4) NULL,
			counting_started_at_gmt DATETIME NULL,
			counting_by BIGINT NULL,
			float_source VARCHAR(16) NULL,
			carried_from_closure_id CHAR(36) NULL,
			joined_session_id CHAR(36) NULL,
			closed_at_gmt DATETIME NULL,
			closed_by BIGINT NULL,
			approved_by BIGINT NULL,
			approved_counted LONGTEXT NULL,
			approved_expected LONGTEXT NULL,
			counted LONGTEXT NULL,
			closure_id CHAR(36) NULL,
			created_at_gmt DATETIME NOT NULL,
			number BIGINT NULL,
			printed_number BIGINT NULL,
			print_count INT NOT NULL DEFAULT 0,
			last_printed_at_gmt DATETIME NULL,
			closure LONGTEXT NULL,
			movements LONGTEXT NULL,
			PRIMARY KEY  (id),
			KEY register_status (register_id, status),
			KEY store_status (store_id, status),
			UNIQUE KEY register_number (register_id, number),
			UNIQUE KEY closure_id (closure_id),
			KEY store_closed (store_id, closed_at_gmt),
			KEY joined_session (joined_session_id)
		) {$charset_collate};";
	}

	/** Read one row.
	 *
	 * @param string $id UUID.
	 */
	public function get( string $id ): ?array {
		$rows = $this->list( array( 'id' => $id ) );
		return $rows[0] ?? null;
	}

	/** List newest sessions with optional equality filters.
	 *
	 * @param array $args Filters and pagination.
	 * @throws \RuntimeException When the read fails (a column a stalled upgrade has not added).
	 */
	public function list( array $args ): array {
		global $wpdb;
		$this->ensure_installed();
		$table = $this->table_name();
		$where = array( '1=1' );
		foreach ( array( 'id', 'register_id', 'status', 'store_id' ) as $key ) {
			if ( 'store_id' === $key && isset( $args[ $key ] ) && is_array( $args[ $key ] ) ) {
				$where[] = Store_Reach::store_predicate( (array) $args['store_id'] );
			} elseif ( array_key_exists( $key, $args ) && 'all' !== $args[ $key ] ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Allowlisted column.
				$where[] = null === $args[ $key ] ? "{$key} IS NULL" : $wpdb->prepare( "{$key} = %s", $args[ $key ] );
			}
		}
		if ( ! array_key_exists( 'id', $args ) ) {
			$where[] = 'joined_session_id IS NULL';
		}
		if ( ! empty( $args['not_closed'] ) ) {
			$where[] = "status != 'closed'";
		}
		$where = implode( ' AND ', $where );
		$limit = max( 1, min( 100, (int) ( $args['per_page'] ?? 50 ) ) );
		$offset = ( max( 1, (int) ( $args['page'] ?? 1 ) ) - 1 ) * $limit;
		$columns = self::COLUMNS;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Owned table, fixed columns, prepared predicates, integer pagination.
		$rows = $wpdb->get_results( "SELECT {$columns} FROM {$table} WHERE {$where} ORDER BY opened_at_gmt DESC, id DESC LIMIT {$limit} OFFSET {$offset}", ARRAY_A );
		// A failed read (a column a stalled upgrade has not added yet) is an error, never an
		// empty list that the detail route would answer 404 for (CodeRabbit, #2479).
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( 'Register session read failed.' );
		}
		return array_map( array( self::class, 'normalize_row' ), $rows );
	}

	/** Refused openings joined to this session, in arrival order.
	 *
	 * @param string $session_id Session UUID.
	 * @throws \RuntimeException On read failure.
	 */
	public function joined_to( string $session_id ): array {
		global $wpdb;
		$this->ensure_installed();
		$table = $this->table_name();
		$columns = self::COLUMNS;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Owned table and fixed columns.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT {$columns} FROM {$table} WHERE joined_session_id = %s ORDER BY created_at_gmt, id", $session_id ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( 'Register session read failed.' );
		}
		return array_map( array( self::class, 'normalize_row' ), $rows );
	}

	/** Session ids counted together, starting with the drawer's own session.
	 *
	 * @param string $session_id Session UUID.
	 * @return string[]
	 */
	public function member_ids( string $session_id ): array {
		return array_merge( array( $session_id ), array_column( $this->joined_to( $session_id ), 'id' ) );
	}

	/** Current (not closed) sessions keyed by register id; one query for the whole list.
	 *
	 * @param string[] $register_ids Register UUIDs.
	 * @throws \RuntimeException On read failure.
	 */
	public function open_for_registers( array $register_ids ): array {
		global $wpdb;
		if ( ! $register_ids ) {
			return array();
		}
		$this->ensure_installed();
		$table = $this->table_name();
		$columns = self::COLUMNS;
		$placeholders = implode( ', ', array_fill( 0, count( $register_ids ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Owned table, fixed columns and generated placeholders.
		$sql = $wpdb->prepare( "SELECT {$columns} FROM {$table} WHERE register_id IN ({$placeholders}) AND status != 'closed' ORDER BY opened_at_gmt DESC, id DESC", array_values( $register_ids ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( 'Register session read failed.' );
		}
		$sessions = array();
		foreach ( $rows as $row ) {
			if ( ! isset( $sessions[ $row['register_id'] ] ) ) {
				$sessions[ $row['register_id'] ] = self::normalize_row( $row );
			}
		}
		return $sessions;
	}

	/** Cast stored session types consistently for single and batch reads.
	 *
	 * @param array $row Raw session row.
	 */
	private static function normalize_row( array $row ): array {
		foreach ( array( 'store_id', 'opened_by', 'counting_by', 'closed_by', 'approved_by' ) as $key ) {
			$row[ $key ] = null === $row[ $key ] ? null : (int) $row[ $key ];
		}
		foreach ( array( 'counted', 'approved_counted', 'approved_expected' ) as $key ) {
			$row[ $key ] = null === $row[ $key ] ? null : json_decode( $row[ $key ], true );
		}
		return $row;
	}

	/** Insert validated opening fields; replay preserves the original.
	 *
	 * @return array|\WP_Error
	 * @param array         $fields Opening fields.
	 * @param callable|null $under_lock Optional opening validation under the register lock.
	 * @throws \RuntimeException On database failure.
	 */
	public function create( array $fields, ?callable $under_lock = null ) {
		$existing = $this->get( $fields['id'] );
		if ( $existing ) {
			// An idempotent replay, not a fault: the outbox retries a write whose response
			// was lost, and returning the existing row IS the success path. A warning here
			// would appear in the merchant's log for every recovered network timeout.
			$this->log_replay( $existing );
			return $existing['joined_session_id'] ? $this->joined_refusal( $existing ) : $existing;
		}
		return ( new Register_Store() )->with_lock(
			$fields['register_id'],
			function () use ( $fields, $under_lock ) {
				return $this->insert_open_session( $fields, $under_lock );
			},
			'Session register lock failed.',
			array( 'session_id' => $fields['id'] )
		);
	}

	/** Check uniqueness and insert while create() holds the register lock.
	 *
	 * @param array         $fields Opening fields.
	 * @param callable|null $under_lock Optional opening validation under the register lock.
	 * @return array|\WP_Error
	 * @throws \RuntimeException On database failure.
	 */
	private function insert_open_session( array $fields, ?callable $under_lock = null ) {
		global $wpdb;
		$existing = $this->get( $fields['id'] );
		if ( $existing ) {
			$this->log_replay( $existing );
			return $existing['joined_session_id'] ? $this->joined_refusal( $existing ) : $existing;
		}
		if ( $under_lock ) {
			$validated = $under_lock( $fields );
			if ( is_wp_error( $validated ) ) {
				return $validated;
			}
			$fields = is_array( $validated ) ? $validated : $fields;
		}
		$open = $this->list(
			array(
				'register_id' => $fields['register_id'],
				'not_closed' => true,
			)
		);
		// A register can move stores mid-session, and its sales must stay with their store.
		$store_id = isset( $fields['store_id'] ) ? (int) $fields['store_id'] : null;
		$joins = $open && empty( $fields['carried_from_closure_id'] ) && $open[0]['store_id'] === $store_id;
		if ( ! $open || $joins ) {
			$fields['status'] = $joins ? 'closed' : 'open';
			$fields['created_at_gmt'] = current_time( 'mysql', true );
			if ( $joins ) {
				$fields['joined_session_id'] = $open[0]['id'];
				$fields['counting_started_at_gmt'] = $fields['created_at_gmt'];
				$fields['closed_at_gmt'] = $fields['created_at_gmt'];
			}
			$fields['opening_variance'] = null === $fields['expected_float'] ? null : $wpdb->get_var( $wpdb->prepare( 'SELECT CAST(%s AS DECIMAL(19,4)) - CAST(%s AS DECIMAL(19,4))', $fields['counted_float'], $fields['expected_float'] ) );
			if ( false === $wpdb->insert( $this->table_name(), $fields ) ) {
				Logger::warning(
					'Register session write refused: storage operation failed',
					array(
						'session_id' => $fields['id'],
						'user_id' => get_current_user_id(),
					)
				);
				throw new \RuntimeException( 'Session write failed.' );
			}
		}
		if ( $open ) {
			Logger::warning(
				'Register session opening refused: register already has an open session',
				array(
					'register_id' => $fields['register_id'],
					'session_id' => $open[0]['id'],
					'requested_session_id' => $fields['id'],
					'status' => $open[0]['status'],
					'user_id' => get_current_user_id(),
				)
			);
			if ( $joins ) {
				return $this->joined_refusal( $fields );
			}
			return new \WP_Error(
				'wcpos_session_already_open',
				__( 'This register already has an open session.', 'woocommerce-pos' ),
				array(
					'status' => 409,
					'session_id' => $open[0]['id'],
				)
			);
		}
		$row = $this->get( $fields['id'] );
		Logger::log(
			'Register session opened',
			array(
				'session_id' => $row['id'],
				'register_id' => $row['register_id'],
				'counted_float' => $row['counted_float'],
				'user_id' => $row['opened_by'],
			)
		);
		return $row;
	}

	/** Reproduce the original refusal even after the drawer has closed.
	 *
	 * @param array $row Saved joined session.
	 */
	public function joined_refusal( array $row ): \WP_Error {
		return new \WP_Error(
			'wcpos_session_already_open',
			__( 'This register already has an open session.', 'woocommerce-pos' ),
			array(
				'status' => 409,
				'session_id' => $row['joined_session_id'],
				'joined' => true,
			)
		);
	}

	/** An idempotent replay returned the existing row: the success path, not a fault.
	 *
	 * The REST controller answers a replay before create() runs, so it calls this too;
	 * without it a recovered network timeout leaves no server record at all.
	 *
	 * @param array $row Existing session row.
	 */
	public function log_replay( array $row ): void {
		Logger::log(
			'Register session already recorded; returning the existing row',
			array(
				'session_id' => $row['id'],
				'register_id' => $row['register_id'],
			)
		);
	}

	/** The cashier responsible for the drawer may not sign off its own variance.
	 *
	 * The REST layer refuses an approver who is the current requester, but the
	 * session records its cashier as opened_by, and after a user switch the two
	 * differ: the opener's credentials would then approve the shortfall on the
	 * drawer they opened. This is the one place both approval routes pass through.
	 *
	 * @param array $session Current row.
	 * @param int   $user_id Proposed approver.
	 */
	private function refuse_own_approval( array $session, int $user_id ): ?\WP_Error {
		if ( $user_id !== (int) $session['opened_by'] ) {
			return null;
		}
		return new \WP_Error(
			'wcpos_override_refused',
			__( 'The cashier who opened this session cannot approve it.', 'woocommerce-pos' ),
			array( 'status' => 403 )
		);
	}

	/** Stamp a manager approval only while the session is counting.
	 *
	 * @param array      $session Current row.
	 * @param int        $user_id Approving manager.
	 * @param array|null $counted Approved tender counts.
	 * @return array|\WP_Error
	 * @throws \RuntimeException On database failure.
	 */
	public function approve( array $session, int $user_id, ?array $counted = null ) {
		$approve = function () use ( $session, $user_id, $counted ) {
			global $wpdb;
			$refused = $this->refuse_own_approval( $session, $user_id );
			if ( $refused ) {
				return $refused;
			}
			$updated = $wpdb->update(
				$this->table_name(),
				array(
					'approved_by' => $user_id,
					'approved_counted' => null === $counted ? null : wp_json_encode( $counted ),
					'approved_expected' => wp_json_encode( Session_Figures::for_session( $session )->expected() ),
				),
				array(
					'id' => $session['id'],
					'status' => 'counting',
				)
			);
			if ( false === $updated ) {
				Logger::warning(
					'Register session write refused: storage operation failed',
					array(
						'session_id' => $session['id'],
						'user_id' => get_current_user_id(),
					)
				);
				throw new \RuntimeException( 'Session write failed.' );
			}
			if ( 0 === $updated ) {
				Logger::warning(
					'Register session approval refused: status changed or approval already recorded',
					array(
						'session_id' => $session['id'],
						'user_id' => $user_id,
						'status' => $this->get( $session['id'] )['status'] ?? null,
					)
				);
				return new \WP_Error( 'wcpos_session_transition_refused', __( 'The session state has changed.', 'woocommerce-pos' ), array( 'status' => 409 ) );
			}
			Logger::log(
				'Register session approved',
				array(
					'session_id' => $session['id'],
					'user_id' => $user_id,
				)
			);
			return $this->get( $session['id'] );
		};
		return ( new Register_Store() )->with_lock( $session['register_id'], $approve, 'Session register lock failed.' );
	}

	/** Apply a validated transition, conditional on the observed state.
	 *
	 * @return array|\WP_Error
	 *
	 * @param array      $session Current row.
	 * @param array      $fields Transition fields; a close may carry the closure id, number and printed number.
	 * @param bool       $printed Closure already printed; record missing approval instead of refusing.
	 * @param array|null $approval_missing Server variance and threshold finding, if any.
	 * @param bool       $locked_by_caller Caller owns the register lock through commit/rollback.
	 * @throws \RuntimeException On database failure.
	 */
	public function transition( array $session, array $fields, bool $printed = false, ?array &$approval_missing = null, bool $locked_by_caller = false ) {
		$approval_missing = null;
		$transition = function () use ( $session, $fields, $printed, &$approval_missing ) {
			global $wpdb;
			if ( isset( $fields['approved_by'] ) ) {
				$refused = $this->refuse_own_approval( $session, (int) $fields['approved_by'] );
				if ( $refused ) {
					return $refused;
				}
			}
			$bound = false;
			if ( 'closed' === $fields['status'] ) {
				$threshold = Settings::instance()->get_general_settings()['variance_threshold'] ?? '';
				$threshold = apply_filters( 'wcpos_session_variance_threshold', $threshold, $session );
				$threshold = apply_filters_deprecated( 'woocommerce_pos_session_variance_threshold', array( $threshold, $session ), '2.0.0', 'wcpos_session_variance_threshold' );
				$approved = Closure_Store::tenders( $session['approved_counted'] ?? null );
				$counted = Closure_Store::tenders( $fields['counted'] );
				if ( 'closed' === $session['status'] && Closure_Store::tenders( $session['counted'] ) != $counted ) {
					return new \WP_Error( 'wcpos_closure_counted_mismatch', __( 'The closure count differs from the closed session.', 'woocommerce-pos' ), array( 'status' => 409 ) );
				}
				$expected = $fields['expected'] ?? Session_Figures::for_session( $session )->expected();
				unset( $fields['expected'] ); // Closure snapshot, not a session column.
				$approved_expected = Closure_Store::tenders( $session['approved_expected'] ?? null, true );
				$current_expected = Closure_Store::tenders( $expected, true );
				if ( null !== $approved && null !== $counted ) {
					ksort( $approved );
					ksort( $counted );
				}
				if ( null !== $approved_expected && null !== $current_expected ) {
					ksort( $approved_expected );
					ksort( $current_expected );
				}
				$bound = null !== $session['approved_by'] && null !== $approved && $approved === $counted
					&& null !== $approved_expected && $approved_expected === $current_expected;
				if ( ! $bound && ! isset( $fields['approved_by'] ) && is_string( $threshold ) && preg_match( '/^\d+(?:\.\d+)?$/D', $threshold ) ) {
					// Truncate, not round: a four-decimal variance above the threshold must still require approval.
					$comparison_threshold = preg_replace( '/(\.\d{4})\d+$/D', '$1', $threshold );
					$variance = $wpdb->get_row(
						$wpdb->prepare(
							'SELECT variance, ABS(variance) > CAST(%s AS DECIMAL(65,4)) AS exceeds_threshold FROM (SELECT CAST(%s AS DECIMAL(65,4)) - CAST(%s AS DECIMAL(65,4)) AS variance) AS amounts',
							$comparison_threshold,
							$fields['counted']['cash'],
							$expected['cash']
						),
						ARRAY_A
					);
					if ( null === $variance ) {
						Logger::warning( 'Register session closing refused: variance calculation failed', array( 'session_id' => $session['id'] ) );
						throw new \RuntimeException( 'Session variance calculation failed.' );
					}
					if ( '1' === $variance['exceeds_threshold'] && $printed ) {
						$approval_missing = array(
							'variance' => $variance['variance'],
							'threshold' => $threshold,
						);
					}
					if ( '1' === $variance['exceeds_threshold'] && ! $printed ) {
						Logger::warning(
							'Register session closing refused: variance requires manager approval',
							array(
								'session_id' => $session['id'],
								'variance' => $variance['variance'],
								'threshold' => $threshold,
								'user_id' => get_current_user_id(),
							)
						);
						return new \WP_Error(
							'wcpos_override_refused',
							__( 'Manager approval is required to close this session.', 'woocommerce-pos' ),
							array(
								'status' => 403,
								'variance' => $variance['variance'],
								'threshold' => $threshold,
							)
						);
					}
				}
			}
			if ( 'closed' === $fields['status'] ) {
				if ( isset( $fields['approved_by'] ) ) {
					$fields['approved_counted'] = wp_json_encode( $counted );
					$fields['approved_expected'] = wp_json_encode( $expected );
				} elseif ( ! $bound ) {
					$fields += array(
						'approved_by' => null,
						'approved_counted' => null,
						'approved_expected' => null,
					);
				}
			}
			$where = array(
				'id' => $session['id'],
				'status' => $session['status'],
			);
			if ( isset( $fields['closure_id'] ) ) {
				// A session carries one closure document; never overwrite it.
				$where['closure_id'] = null;
			}
			if ( 'closed' === $fields['status'] ) {
				foreach ( array( 'approved_by', 'approved_counted', 'approved_expected' ) as $key ) {
					$where[ $key ] = is_array( $session[ $key ] ) ? wp_json_encode( $session[ $key ] ) : $session[ $key ];
				}
			}
			if ( 'closed' === $session['status'] ) {
				unset( $fields['counted'] );
			}
			if ( isset( $fields['counted'] ) ) {
				$fields['counted'] = wp_json_encode( $fields['counted'] );
			}
			$updated = $wpdb->update(
				$this->table_name(),
				$fields,
				$where
			);
			if ( false === $updated ) {
				// Closure_Store runs this inside its transaction and restates the failure
				// after the rollback, where a warning survives database logging.
				if ( ! isset( $fields['closure_id'] ) ) {
					Logger::warning(
						'Register session write refused: storage operation failed',
						array(
							'session_id' => $session['id'],
							'user_id' => get_current_user_id(),
						)
					);
				}
				throw new \RuntimeException( 'Session write failed.' );
			}
			$row = $this->get( $session['id'] );
			$observed_status = 'closed' === $fields['status'] ? $session['status'] : $fields['status'];
			if ( 0 === $updated && ( $row['status'] ?? null ) !== $observed_status ) {
				Logger::warning(
					'Register session transition refused: status changed',
					array(
						'session_id' => $session['id'],
						'from' => $session['status'],
						'to' => $fields['status'],
						'status' => $row['status'] ?? null,
						'user_id' => get_current_user_id(),
					)
				);
				return new \WP_Error( 'wcpos_session_transition_refused', __( 'The session state has changed.', 'woocommerce-pos' ), array( 'status' => 409 ) );
			}
			if ( 0 === $updated && 'closed' === $fields['status'] ) {
				return new \WP_Error( 'wcpos_override_refused', __( 'The session approval has changed.', 'woocommerce-pos' ), array( 'status' => 403 ) );
			}
			// Closure_Store logs its transition after commit, not before a possible rollback.
			if ( $updated > 0 && $session['status'] !== $fields['status'] && ! isset( $fields['closure_id'] ) ) {
				Logger::log(
					'Register session state changed',
					array(
						'session_id' => $session['id'],
						'from' => $session['status'],
						'to' => $fields['status'],
						'user_id' => get_current_user_id(),
						'approved_by' => $row['approved_by'],
					)
				);
			}
			return $row;
		};
		return $locked_by_caller ? $transition() : ( new Register_Store() )->with_lock( $session['register_id'], $transition, 'Session register lock failed.' );
	}
}
