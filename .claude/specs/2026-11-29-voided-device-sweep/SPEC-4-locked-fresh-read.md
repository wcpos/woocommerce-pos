# Codex job spec: voided device sweep 4, the locked loop reads storage, and one row cannot end the run

## Goal

An independent review found three problems in `Payments_Sweeper::run()`.

1. **Stale reads (blocker).** `late_checks()` loads every order in the batch before any lock is taken (`wc_get_order()` plus `Ledger::read()`). That load warms WooCommerce's in-process caches. The locked closure then calls a plain `wc_get_order( $order_id )` and gets the cached copy from before the lock, which can be minutes old. A row that a till answered in another process during the run is then re-dispatched through `intent()` as if it had never been answered.
   - Fix: inside the lock, load the order the way `Ledger::fresh()` does.
2. **A throw ends the whole run.** In the late-check branch, a throw from `$handler->status()`, or a `Ledger_Persistence_Exception` from `apply_result()`, escapes `run()`. That branch sits outside the per-order `try`, and `Order_Lock::with_lock()` catches nothing.
   - Fix: catch both in the late-check branch only.
3. **A non-array answer crashes.** A handler answer whose `provider_refs` is not an array raises a TypeError at the `+`.

## Stakes

This is a money path on the core plugin. The pending and authorized branches must behave exactly as before, apart from reading fresh state under the lock. There is no new table, option, status or hook.

## In scope (the only files you may edit)

- `includes/Payments/Contract/Ledger.php`: change `private function fresh( int $id ): WC_Order` to `public function fresh( int $id ): WC_Order`. That is the only change in this file: keep its body and docblock exactly as they are.
- `includes/Payments/Contract/Payments_Sweeper.php`: the edits below, inside `run()` only.
- `tests/includes/Payments/Contract/Test_Payments_Sweeper.php`:
  - add three test methods;
  - add a `$on_status` hook to `Sweep_Test_Handler`;
  - add one reset line to `setUp()`.

## Out of scope (do not edit)

- `late_checks()`: keep it as it is.
- Every other method in both source files.
- The existing tests and helpers, except the `setUp()` line and `Sweep_Test_Handler` change named here.
- Every other file.

## Interfaces and constraints

### `Payments_Sweeper::run()`, locked closure

Replace the start of the closure:

```php
$order = wc_get_order( $order_id );
if ( ! $order instanceof WC_Order ) {
	return;
}
$ledger = Ledger::instance();
```

with:

```php
$ledger = Ledger::instance();
// Read storage under the lock: late_checks() loaded this order before any lock was taken, and that copy can be minutes old.
try {
	$order = $ledger->fresh( $order_id );
} catch ( Ledger_Persistence_Exception $error ) {
	return;
}
```

Make no other change outside the late-check branch.

### Late-check branch (the `if ( Ledger::awaits_late_check( $row ) )` block)

1. **`status()` call.** Wrap `$handler->status( $row )` so that any `\Throwable` it throws becomes `new \WP_Error( 'wcpos_late_check_threw', $error->getMessage() )`. The existing `is_wp_error( $patch )` path then logs it and counts the attempt.
   - The `$handler ? … : array()` behaviour for a missing handler is unchanged.
2. **N4.** Build the refs with
   `$refs + ( is_array( $patch['provider_refs'] ?? null ) ? $patch['provider_refs'] : array() )`
   in place of `$refs + ( $patch['provider_refs'] ?? array() )`.
3. **Writes.** Wrap everything from the first `$ledger->apply_result(` call through the end of the order-note `if`, both `apply_result` calls included, in:

   ```php
   try { … } catch ( Ledger_Persistence_Exception $error ) {
       Logger::log( sprintf( 'WCPOS payment sweep %s: late check: %s', $row['id'], $error->getMessage() ) );
   }
   ```

   The `continue;` stays after the try/catch.
4. Leave everything else in the branch unchanged: the guards, the attempts counter, the `unset( $patch['event_id'] )` and the note text.

### Tests (`Test_Payments_Sweeper.php`)

**Handler hook and reset.**
- `Sweep_Test_Handler` gains `public static $on_status = null;`.
- `status()` records the call into `self::$calls` first, as now. Then, if `self::$on_status` is set, it calls `( self::$on_status )( $row )`. Then it returns as now.
- `setUp()` gains `Sweep_Test_Handler::$on_status = null;`.

Add the three tests after `test_sweeper_never_late_checks_a_failed_device_row()`. Use `// Arrange.`, `// Act.` and `// Assert.` comments, and write any associative array with more than one item one item per line, with trailing commas.

**1. `test_sweeper_locked_loop_reads_a_row_another_process_answered_after_the_run_began(): void`**

- Arrange:
  - `Sweep_Test_Handler::$patch = array();`
  - `list( $a, $a_id ) = $this->leg( 600 );`, then `$this->backdate_modified( $a, time() - 7200 );`
  - `list( $b, $b_id ) = $this->leg( 600, array( 'provider_refs' => array( 'reader' => 'sn-1' ) ) );`, then `$this->backdate_modified( $b, time() - 3600 );`
  - B's row is unanswered: it has no `action` ref.
  - Set `Sweep_Test_Handler::$on_status` to a closure that, only when `$row['id'] === $a_id`, rewrites B's stored ledger JSON with raw `$wpdb` calls, as another PHP process would.
    - Read `meta_value` for `Ledger::META_KEY` and B's order id. Use `wc_orders_meta` with `order_id` under HPOS, and `postmeta` with `post_id` otherwise; `\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()` decides.
    - Set `payments[0]['provider_refs']['action'] = 'till-action'` and write it back with `$wpdb->update`.
    - Under HPOS, when `OrderUtil::is_custom_order_tables_in_sync()` is true, also update `postmeta` the same way.
    - Do not call any cache function.
    - Put a `// phpcs:ignore` with a reason on any line phpcs flags for the direct queries, as the existing fixtures in `Test_Ledger_Write.php` do.
  - Call `wp_cache_flush();` last, so the run starts with cold caches, as a cron request does.
- Act: `( new Payments_Sweeper() )->run();`
- Assert:
  - `$a_id` is in `Sweep_Test_Handler::$calls`.
  - `$b_id` is in `Sweep_Test_Handler::$calls`.
  - `$b_id` is not in `array_column( Sweep_Test_Handler::$intents, 0 )`, with the message `'B was re-dispatched from a stale read'`.

**2. `test_sweeper_late_check_counts_a_throwing_status_as_an_attempt(): void`**

- Arrange:
  - `list( $voided, $voided_id ) = $this->voided_device_leg( 600 );`, then `$this->backdate_modified( $voided, time() - 7200 );`
  - `list( $later, $later_id ) = $this->leg( 600 );`, then `$this->backdate_modified( $later, time() - 3600 );`
  - `Sweep_Test_Handler::$on_status` throws `new \RuntimeException( 'reader offline' )` when `$row['id'] === $voided_id`.
- Act: `( new Payments_Sweeper() )->run();`
- Assert:
  - `$this->row( $voided, $voided_id )['provider_refs']['late_attempts']` is `1`.
  - `late_checked` in those refs is empty: use `assertEmpty( … ?? null )`.
  - `$later_id` is in `Sweep_Test_Handler::$calls`.

**3. `test_sweeper_late_check_write_failure_does_not_end_the_run(): void`**

- Arrange:
  - `Sweep_Test_Handler::$patch = array( 'status' => 'voided' );`
  - `list( $voided, $voided_id ) = $this->voided_device_leg( 600 );`, then `$this->backdate_modified( $voided, time() - 7200 );`
  - `list( $later, $later_id ) = $this->leg( 600 );`, then `$this->backdate_modified( $later, time() - 3600 );`
  - Make every save of `$voided`'s order lose its ledger meta, so `Ledger::write()` throws `Ledger_Persistence_Exception`.
    - Add a `woocommerce_after_order_object_save` action at priority 1. When the saved object's id is `$voided->get_id()`, it deletes the `Ledger::META_KEY` meta row for that id with `$wpdb->delete` (HPOS or posts table, as in test 1).
    - This is the same technique as `lose_rows()` in `Test_Ledger_Write.php`.
  - Capture log lines with the same `wcpos_logging` style filter the existing log tests in this file use (around line 708), and remove both hooks in a `finally` after the run.
- Act: `( new Payments_Sweeper() )->run();`, inside `try`/`finally`.
- Assert:
  - `$later_id` is in `Sweep_Test_Handler::$calls`.
  - At least one captured log line contains both `$voided_id` and `'late check'`.

## Do not

- Change `late_checks()`, the pending or authorized branches, `Ledger::fresh()`'s body, or any other method.
- Catch `\Throwable` around the writes: only `Ledger_Persistence_Exception` is caught there.
- Add a table, option, status, hook or constant.
- Run phpcbf.
- Commit or push.
- Create plan, notes or scratch files.

## Pre-authorised actions

- Edit the in-scope files as described.
- Run the acceptance commands.

## Budget

- Max non-test lines changed: 45 (re-indenting the writes inside the try counts)
- Max total lines changed: 170

If you are about to exceed either, STOP and report why instead of continuing.

## Acceptance criteria (runnable)

```sh
php -l includes/Payments/Contract/Payments_Sweeper.php
php -l includes/Payments/Contract/Ledger.php
php -l tests/includes/Payments/Contract/Test_Payments_Sweeper.php
grep -c "public function fresh( int \$id ): WC_Order" includes/Payments/Contract/Ledger.php   # prints 1
grep -c "\$order = \$ledger->fresh( \$order_id );" includes/Payments/Contract/Payments_Sweeper.php   # prints 1
grep -c "wcpos_late_check_threw" includes/Payments/Contract/Payments_Sweeper.php   # prints 1
grep -c "function test_sweeper_locked_loop_reads_a_row_another_process_answered_after_the_run_began(): void" tests/includes/Payments/Contract/Test_Payments_Sweeper.php   # prints 1
grep -c "function test_sweeper_late_check_counts_a_throwing_status_as_an_attempt(): void" tests/includes/Payments/Contract/Test_Payments_Sweeper.php   # prints 1
grep -c "function test_sweeper_late_check_write_failure_does_not_end_the_run(): void" tests/includes/Payments/Contract/Test_Payments_Sweeper.php   # prints 1
git diff --stat   # only the three in-scope files
```

## Reviewer reruns (not for Codex)

- The full Sweeper, Ledger, Ledger_Write, Settlement and Payments_Controller suites pass.
- phpcs is clean on both source files.
- Each of these mutations fails a new test:
  - the fresh load reverted to `wc_get_order()`;
  - the `status()` catch removed;
  - the write catch removed.
- The spec-1 mutation set still kills the same mutations as before.

## Environment

- Network: no
- Writable outside the worktree: none

## Output expected

End with the report format from ~/.codex/AGENTS.md (STATUS / CHANGED /
ACCEPTANCE / NOT DONE / QUESTIONS / NOTES / BEHAVIOUR CHANGES).
