# Codex job spec — one late look at a voided device payment

## Goal

A device payment voided at the till can still be charged on the reader a moment later (a late tap). SumUp sends no webhook for device payments, and the till stops polling at the void, so nobody ever learns about that charge. After this change the payments sweep asks the provider about each voided device row **once**, at least the sweep threshold (5 minutes) after the void, applies the answer, and marks the row so it is never asked again. Pro already turns a "completed" answer on a voided row into an order note and an event (`Status_Map::apply()` → `Late_Completion::record()`), so Free only has to ask.

## Stakes

Core plugin payment ledger and its sweep index (one-way door). The row's status, amount and currency never change: a voided row stays voided. The danger is the index. An order that stays in `_wcpos_payment_live` without making progress is picked again by every sweep run (oldest-modified first, batch 50), so every path through the new branch must either set the marker or leave the row for a later run on purpose (fresh row, per-run cap). Combination table:

| Case | Expected | Test |
|---|---|---|
| voided device row, older than the threshold, provider answers "still voided" | one `status()` call; row stays voided; `provider_refs.late_checked` set; order leaves the index; a second run makes no call | `test_sweeper_looks_once_at_a_stale_voided_device_row` |
| as above, provider answer carries a late charge (refs and events) | the answer's `provider_refs` and `events` stored with the marker; status, amount, currency unchanged | `test_sweeper_stores_a_late_charge_on_a_voided_device_row` |
| voided device row younger than the threshold | no call, no marker, order stays in the index | `test_sweeper_waits_for_a_fresh_voided_device_row` |
| `status()` returns a WP_Error | the look is spent: marker set, no retry on the next run | `test_sweeper_spends_the_look_when_the_status_call_fails` |
| no handler resolves for the row | the look is spent without a call: marker set | `test_sweeper_spends_the_look_when_no_handler_resolves` |
| more voided device rows than the per-run cap | 10 calls in the first run, the rest in the next | `test_sweeper_late_checks_at_most_ten_rows_per_run` |
| voided row whose capture mode is not `device` | never indexed, never asked | `test_sweeper_never_asks_about_a_voided_non_device_row` |
| voided device row that already has `late_checked` | never indexed, never asked | covered by the second run in the first test |
| pending, authorized, captured, failed device rows | unchanged behaviour | the existing `Test_Payments_Sweeper.php` and `Test_Ledger*.php` suites |

## In scope (the only files you may edit)

- `includes/Payments/Contract/Ledger.php`
- `includes/Payments/Contract/Payments_Sweeper.php`
- `tests/includes/Payments/Contract/Test_Payments_Sweeper.php`

## Out of scope (do not edit)

- `includes/Payments/Contract/Payment_Index.php`
- `includes/Payments/Contract/Settlement.php`
- `includes/Payments/Contract/Capture_Mode_Registry.php`
- `tests/Helpers/Ledger_Seed.php`
- Every other file, including other test files, docs and the changelog.

## Context

- `Ledger::index_live()` (`Ledger.php:2960`) builds the sweep index `_wcpos_payment_live`. Its row condition (`:2965`) lists pending and authorized rows, rows owing a command, and uncounted captured rows of a due completion. A voided row drops out on the void's own write. `index_live()` runs only on a ledger write (`:2472`, `:2772`), so rows voided before this change enter the index only if their order is written again.
- `Ledger::is_unanswered()` (`Ledger.php:3110`) is a public static row predicate. The new predicate goes directly after it, in the same style.
- `Payments_Sweeper::run()` (`Payments_Sweeper.php:114`) loops over `Payment_Index::order_ids_with_live_legs( $batch )`. Inside the per-order closure it loops over `$ledger->read( $order )`. At `:132-135` it computes `$updated` and skips every row that is not pending or authorized, or not older than `$threshold`. The handler is resolved after that, at `:136` (`Capture_Mode_Registry::instance()->resolve( $row['capture_mode'], $row['provider'] ?? null )`).
- `Ledger::apply_result( $order, $id, $patch, false )` is how the sweep writes a provider answer (see `:151`, `:182`). On a voided row, a patch with no `status`, or with `status` `voided`, passes `apply_transition()` (same status), which copies `events` (wholesale) and merges `provider_refs` (non-null keys). `refusal_error()` only refuses failed rows.
- Pro's device `status()` returns the whole row: unchanged when the provider still says cancelled, or with `provider_refs.late_completion`, a new event, and an order note when it says completed. Without `provider_refs.payment_intent` it returns the row with no provider call.
- Tests: `Test_Payments_Sweeper.php`. `setUp()` registers the fake `Sweep_Test_Handler` under `sweep_test`. Its `status()` records `$row['id']` in `Sweep_Test_Handler::$calls` and returns `Sweep_Test_Handler::$patch` (any value, a `WP_Error` included). The `leg( int $age, array $extra )` helper seeds one row (default `capture_mode` `sweep_test`, `status` `pending`; `$extra` overrides) through `Ledger_Seed::rows()`, then backdates its `updated_at_gmt` and `created_at_gmt` by `$age` seconds. `row( $order, $id )` reads it back. `backdate_modified()` exists for ordering orders.
- `Payment_Index::order_ids_with_live_legs( int $limit ): int[]` reads the index.

## Interfaces and constraints

1. `Ledger.php`: add, directly after `is_unanswered()`:

   ```php
   public static function awaits_late_check( array $row ): bool
   ```

   with a docblock saying what it is for (a voided device payment the sweep has not yet asked its provider about: a reader can still take a late tap, and a device provider may send no webhook). It returns true only when `status` is `voided`, `capture_mode` is `device`, and `provider_refs.late_checked` is empty.

2. `index_live()`: a row for which `self::awaits_late_check( $row )` is true is also listed. Add it to the existing condition. Update the method's docblock sentence that lists what the index holds.

3. `Payments_Sweeper.php`: add a class constant with a comment:

   ```php
   const LATE_CHECKS_PER_RUN = 10;
   ```

   The comment says it bounds one run's provider calls for late looks: each look is one provider fetch (up to a 30 s HTTP timeout), so ten keep a run under the ten-minute interval even when the provider is down.

4. `run()`: a counter of looks taken, shared across every order in the run (start at 0 before the order loop and pass it by reference into the closure). In the row loop, before the existing pending/authorized filter:

   - When `Ledger::awaits_late_check( $row )`:
     - If `$updated` is false or not older than `$threshold` (the same comparison the existing filter uses), or the counter has reached `self::LATE_CHECKS_PER_RUN`: `continue` with no write.
     - Otherwise increment the counter and resolve the handler the same way as `:136`.
       - With a handler, call `$handler->status( $row )` once. On a `WP_Error`, log it with `Logger::log()` in the sweep's existing format (`'WCPOS payment sweep %s: late check: %s'`, row id and error message) and use an empty patch. On an array, use it as the patch.
       - With no handler, use an empty patch and make no call.
     - Set `$patch['provider_refs']['late_checked']` to `gmdate( 'c' )`, keeping any other `provider_refs` the patch carries.
     - Write it with `$ledger->apply_result( $order, $row['id'], $patch, false )`. If that returns a `WP_Error`, log it in the same format.
     - `continue`: the row never reaches the pending/authorized code below.
   - The rest of the loop is unchanged.

5. Never change a voided row's status, amount or currency. Never call `intent()`, `void()` or `capture()` for these rows.

6. Tests, all in `Test_Payments_Sweeper.php`, Arrange / Act / Assert comments, `assertSame` where it fits:
   - In `setUp()`, also register `Sweep_Test_Handler` under the key `device:sweep_test`, so a row with `capture_mode` `device` and `provider` `sweep_test` resolves to the fake. Do not register plain `device`.
   - Add one private helper, `voided_device_leg( int $age, array $refs = array() ): array`, returning `leg()`'s `[ $order, $id ]` for a row with `status` `voided`, `capture_mode` `device`, `provider` `sweep_test`, and `provider_refs` `array( 'payment_intent' => 'pi_1' ) + $refs`.
   - The seven tests named in the combination table:
     - `looks_once`: `$patch` = `array( 'status' => 'voided' )`, age 600. Before the run, the order id is in `Payment_Index::order_ids_with_live_legs( 50 )`. After one run: `$calls` is `[ $id ]`, status `voided`, `late_checked` is a non-empty string, and the order id is no longer in the index. A second run leaves `$calls` at one entry.
     - `stores_a_late_charge`: `$patch` = `array( 'status' => 'voided', 'provider_refs' => array( 'late_completion' => 'txn_1' ), 'events' => array( array( 'type' => 'late_charge' ) ) )`, age 600. After the run: `late_completion` is `'txn_1'`, `late_checked` is set, `events` equals the patch's events, `payment_intent` is still `'pi_1'`, and status, amount and currency equal the seeded row's.
     - `waits_for_a_fresh`: age 60. After the run: `$calls` is empty, no `late_checked`, the order id is still in the index.
     - `spends_the_look_when_the_status_call_fails`: `$patch` = `new \WP_Error( 'test_down', 'Down' )`, age 600. After the run: one call, status `voided`, `late_checked` set. A second run leaves `$calls` at one entry.
     - `spends_the_look_when_no_handler_resolves`: seed with `provider` `no_such_provider` (override through `leg()` directly, `capture_mode` `device`, `status` `voided`), age 600. After the run: `$calls` is empty and `late_checked` is set.
     - `at_most_ten_rows_per_run`: 11 voided device legs, age 600. After one run, `count( $calls )` is 10. After a second run it is 11.
     - `never_asks_about_a_voided_non_device_row`: `leg( 600, array( 'status' => 'voided' ) )` (capture mode `sweep_test`). The order id is not in the index, and after a run `$calls` is empty.

## Do not

- Add a table, column, option, transient, status, hook or filter. The marker is a `provider_refs` key.
- Add a descriptor flag or any per-provider branching: every device provider gets the look.
- Add retries, back-off, attempt counters or locking. One look per row, whatever happens.
- Touch failed rows, or any status other than voided.
- Refactor or reformat code outside the change, or run phpcbf on whole files.
- Change public signatures other than adding `awaits_late_check()` and the constant.
- Create plan, notes or scratch files.
- Commit or push.

## Pre-authorised actions

- Edit the in-scope files.
- Run the acceptance commands below.

## Budget

- Max non-test lines changed: 45
- Max total lines changed: 200

If you are about to exceed either, STOP and report why instead of continuing.
Splitting the work across more files does not raise the budget.
The budget is a stop rule, not a target: if the work is about to exceed it,
stop and report the overrun and its reason under NOT DONE. Never strip
tests, comments or formatting to fit.
Run every acceptance command in the foreground and wait for its exit code.

## Acceptance criteria (runnable)

```sh
php -l includes/Payments/Contract/Ledger.php
php -l includes/Payments/Contract/Payments_Sweeper.php
php -l tests/includes/Payments/Contract/Test_Payments_Sweeper.php
grep -c "public static function awaits_late_check( array \$row ): bool" includes/Payments/Contract/Ledger.php   # prints 1
grep -c "const LATE_CHECKS_PER_RUN = 10;" includes/Payments/Contract/Payments_Sweeper.php                     # prints 1
grep -c -e "function test_sweeper_.*late" -e "function test_sweeper_looks_once" -e "function test_sweeper_waits_for_a_fresh" -e "function test_sweeper_spends_the_look" -e "function test_sweeper_never_asks_about" tests/includes/Payments/Contract/Test_Payments_Sweeper.php   # prints 7 (0 before this job)
git diff --stat   # only the three in-scope files
```

## Reviewer reruns (not for Codex)

```sh
# wp-env PHPUnit (the sandbox cannot run Docker)
~/.claude/bin/test-slot-run --wait 540 /Users/claude/.claude/jobs/a1d68413/tmp/run-tests.sh tests/includes/Payments/Contract/Test_Payments_Sweeper.php tests/includes/Payments/Contract/Test_Ledger.php
~/.claude/bin/test-slot-run --wait 540 /Users/claude/.claude/jobs/a1d68413/tmp/run-tests.sh tests/includes/Payments/Contract/Test_Ledger_Write.php tests/includes/Payments/Contract/Test_Settlement.php tests/includes/API/V2/Test_Payments_Controller.php
# phpcs on the two source files (wp-env tests-cli)
# Mutations: no index clause; no grace check; no marker on WP_Error; no marker without a handler; no per-run cap; status filter widened to any capture mode
```

## Environment

- Network: no
- Writable outside the worktree: none
- wp-env is not reachable from the sandbox; PHPUnit is the reviewer's rerun.

## Output expected

End with the report format from ~/.codex/AGENTS.md (STATUS / CHANGED /
ACCEPTANCE / NOT DONE / QUESTIONS / NOTES / BEHAVIOUR CHANGES). If the spec is
ambiguous or wrong, stop and put the question under QUESTIONS. Do not guess.
