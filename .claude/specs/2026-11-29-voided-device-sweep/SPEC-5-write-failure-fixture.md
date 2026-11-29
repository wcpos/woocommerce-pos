# Codex job spec: voided device sweep 5, a write-failure fixture that really fails the write

## Goal

`test_sweeper_late_check_write_failure_does_not_end_the_run()` (spec 4) does not make the late-check write throw. Its `woocommerce_after_order_object_save` hook deletes the ledger meta, the write's retry then stores the empty ledger without error, and no `Ledger_Persistence_Exception` is raised. The test therefore fails its log assertion, and it would pass even without the catch it exists to prove.

Replace that fixture with the technique `Test_Ledger_Write::inject()` uses for its completion stage. While the sweep is on the voided order, turn every INSERT or UPDATE query that names `Ledger::META_KEY` into `SELECT 0`. The stored rows then never change, and `Ledger::write()` throws `rows` on its second try.

## Stakes

Test only. There is no source change.

## In scope (the only files you may edit)

- `tests/includes/Payments/Contract/Test_Payments_Sweeper.php`: the Arrange and Act blocks of `test_sweeper_late_check_write_failure_does_not_end_the_run()` only.

## Out of scope (do not edit)

- Every file under `includes/`.
- Every other test method, helper and the `Sweep_Test_Handler` class.
- Every other file.

## Interfaces and constraints

Inside that one test:

1. Remove the `$lose` closure, and its `add_action` and `remove_action` lines on `woocommerce_after_order_object_save`.
2. Add `$losing = false;` and set
   `Sweep_Test_Handler::$on_status = static function ( $row ) use ( &$losing, $voided_id ): void { $losing = $row['id'] === $voided_id; };`
   - The flag is on from the voided row's `status()` call until the next row's `status()` call. That window covers the late-check write.
3. Add a `query` filter:
   `$lose = static fn( $sql ) => $losing && is_string( $sql ) && false !== strpos( $sql, Ledger::META_KEY ) && preg_match( '/^\s*(INSERT|UPDATE)/i', $sql ) ? 'SELECT 0' : $sql;`
   - The closure must capture `$losing` by reference: `use ( &$losing )` on a full `static function`.
   - Register it with `add_filter( 'query', $lose );` before the run.
   - Remove it with `remove_filter( 'query', $lose );` in the existing `finally`, next to the `wcpos_logging` removal.
4. Keep `Sweep_Test_Handler::$patch = array( 'status' => 'voided' );`, the two seeded legs with their backdating, the `wcpos_logging` capture, and both assertions exactly as they are.
5. Keep the `// Arrange.`, `// Act.` and `// Assert.` comments.

## Do not

- Change any source file, any other test, or the handler class.
- Run phpcbf.
- Commit or push.
- Create plan, notes or scratch files.

## Pre-authorised actions

- Edit the in-scope test as described.
- Run the acceptance commands.

## Budget

- Max non-test lines changed: 0
- Max total lines changed: 40

If you are about to exceed either, STOP and report why instead of continuing.

## Acceptance criteria (runnable)

```sh
php -l tests/includes/Payments/Contract/Test_Payments_Sweeper.php
grep -c "woocommerce_after_order_object_save" tests/includes/Payments/Contract/Test_Payments_Sweeper.php   # prints 0
grep -c "add_filter( 'query', \$lose );" tests/includes/Payments/Contract/Test_Payments_Sweeper.php   # prints 1
git diff --stat   # only the in-scope file
```

## Reviewer reruns (not for Codex)

- `Test_Payments_Sweeper.php` passes.
- Removing the write catch in `Payments_Sweeper::run()` fails this test.

## Environment

- Network: no
- Writable outside the worktree: none

## Output expected

End with the report format from ~/.codex/AGENTS.md (STATUS / CHANGED /
ACCEPTANCE / NOT DONE / QUESTIONS / NOTES / BEHAVIOUR CHANGES).
