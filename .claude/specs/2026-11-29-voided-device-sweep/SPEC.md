# Codex job spec — a late look at a voided device payment

## Goal

A device payment voided at the till can still be charged on the reader a moment later (a late tap). SumUp sends no webhook for device payments, and the till stops polling at the void, so nobody learns about that charge. After this change the payments sweep asks the provider about each voided device row at least the sweep threshold (5 minutes) after the void and applies the answer. A real answer ends the looks for that row. A failed call is retried on later runs, up to three attempts, and then the row is marked as unanswered. A `captured` answer on a voided row leaves an order note that the merchant can see. Pro already turns its own "completed" answer on a voided row into an order note and an event (`Status_Map::apply()` → `Late_Completion::record()`, which returns the row still voided), so for Pro, Free only has to ask.

## Stakes

This is the core plugin's payment ledger and its sweep index: money, one-way door. A voided row's status, amount and currency never change.

The danger is the index. An order that stays in `_wcpos_payment_live` is picked again by every sweep run (oldest-modified first, batch 50). So every row leaves after at most three attempts, rows with fewer attempts are asked first, and no run asks about more than ten rows.

Combination table:

| Case | Expected | Test |
|---|---|---|
| voided device row older than the threshold; provider answers "still voided" | one `status()` call; row stays voided; `late_checked` holds a time; the order leaves the index; a second run makes no call | `test_sweeper_looks_once_at_a_stale_voided_device_row` |
| as above, but the answer carries a late charge (refs and events, still voided, as Pro answers) | the answer's `provider_refs` and `events` are stored with the marker; status, amount and currency unchanged | `test_sweeper_stores_a_late_charge_on_a_voided_device_row` |
| the answer's status is `captured` | refused as a transition. The row stays voided, its `provider_refs` (charge ref and marker) are stored, one needs-attention order note is added, and a second run adds no second note | `test_sweeper_notes_a_captured_answer_on_a_voided_device_row` |
| voided device row younger than the threshold | no call, no marker, the order stays in the index | `test_sweeper_waits_for_a_fresh_voided_device_row` |
| `status()` errors once, then answers | first run: `late_attempts` 1, no `late_checked`, still indexed; second run: `late_checked` holds a time | `test_sweeper_late_check_retries_after_an_error` |
| `status()` errors three times | `late_attempts` 3 and `late_checked` `unanswered`; the order leaves the index; a fourth run makes no call | `test_sweeper_late_check_ends_unanswered_after_three_errors` |
| no handler resolves for the row | no call; `late_checked` `unanswered` at once | `test_sweeper_spends_the_look_when_no_handler_resolves` |
| ten rows that already failed once, and one fresh row whose order is newer | the fresh row is among the ten asked | `test_sweeper_late_checks_fewer_attempts_first` |
| eleven voided device rows | ten calls in the first run, the eleventh in the next run | `test_sweeper_late_checks_at_most_ten_rows_per_run` |
| voided row whose capture mode is not `device` | never indexed, never asked | `test_sweeper_never_asks_about_a_voided_non_device_row` |
| the answer carries an `event_id` the row has already seen | the marker still lands and the order leaves the index | `test_sweeper_late_check_lands_when_the_answer_repeats_a_seen_event` |
| row with no `payment_intent` (Pro's `status()` answers the row unchanged, with no provider call) | treated as a real answer: spent on the first look | covered by Pro's handler. Free cannot tell the difference, and no Free test is needed |
| pending, authorized, captured and failed device rows | behaviour unchanged | the existing `Test_Payments_Sweeper.php` and `Test_Ledger*.php` suites |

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

- **The index.** `Ledger::index_live()` (`Ledger.php:2960`) builds the sweep index `_wcpos_payment_live`. Its row condition (`:2965`) lists:
  - pending and authorized rows;
  - rows owing a command;
  - uncounted captured rows of a due completion.

  A voided row drops out on the void's own write. `index_live()` runs only on a ledger write (`:2472`, `:2772`), so rows voided before this change enter the index only if their order is written again. That is intended: there is no backfill.
- **Row predicate.** `Ledger::is_unanswered()` (`Ledger.php:3110`) is a public static row predicate. The new predicate goes directly after it, in the same style.
- **The sweep loop.** `Payments_Sweeper::run()` (`Payments_Sweeper.php:114`):
  - It loops over `Payment_Index::order_ids_with_live_legs( $batch )`.
  - Inside a locked closure per order, it loops over `$ledger->read( $order )`.
  - At `:132-135` it computes `$updated` and skips every row that is not pending or authorized, or not older than `$threshold`.
  - After that filter, at `:136`, it resolves the handler: `Capture_Mode_Registry::instance()->resolve( $row['capture_mode'], $row['provider'] ?? null )`.
  - `:186-191` is the existing needs-attention order note, for an authorization that expired on a paid order. Follow its shape: a `/* translators: */` comment, `__()` with the `woocommerce-pos` domain, `$order->add_order_note()`.
- **Writing an answer.** The sweep writes a provider answer with `Ledger::apply_result( $order, $id, $patch, false )` (see `:151` and `:182`).
  - On a voided row, a patch with no `status` or with `status` `voided` passes `apply_transition()` as a same-status move. That copies `events` wholesale and merges `provider_refs`; a `null` value in `provider_refs` is ignored, so the stored key is left as it is.
  - A patch with `status` `captured` or `authorized` on a voided row returns a `WP_Error` (`wcpos_invalid_transition`) and writes nothing.
  - `refusal_error()` refuses failed rows only.
- **Tests.** In `Test_Payments_Sweeper.php`:
  - `setUp()` registers the fake `Sweep_Test_Handler` under `sweep_test`. Its `status()` records `$row['id']` in `Sweep_Test_Handler::$calls` and returns `Sweep_Test_Handler::$patch`, which may be any value, a `WP_Error` included.
  - `leg( int $age, array $extra )` seeds one row through `Ledger_Seed::rows()` and backdates the row's `updated_at_gmt` and `created_at_gmt` by `$age` seconds. The defaults are `capture_mode` `sweep_test` and `status` `pending`; `$extra` overrides them.
  - `row( $order, $id )` reads a row back.
  - `backdate_modified( $order, $timestamp )` sets an order's modified stamp.
  - `:325` shows how order notes are read: `wp_list_pluck( wc_get_order_notes( array( 'order_id' => ... ) ), 'content' )`.
- **Reading the index.** `Payment_Index::order_ids_with_live_legs( int $limit ): int[]`.

## Interfaces and constraints

1. **`Ledger.php`: the predicate.** Add this directly after `is_unanswered()`:

   ```php
   public static function awaits_late_check( array $row ): bool
   ```

   - Give it a docblock that says what it is for: a voided device payment whose provider the sweep has not yet had an answer from. A reader can still take a late tap, and a device provider may send no webhook.
   - It returns true only when `status` is `voided`, `capture_mode` is `device`, and `provider_refs.late_checked` is empty.

2. **`index_live()`.** A row for which `self::awaits_late_check( $row )` is true is also listed. Add it to the existing condition, and update the docblock sentence that lists what the index holds.

3. **`Payments_Sweeper.php`: two class constants, each with a comment.**
   - `const LATE_CHECKS_PER_RUN = 10;` bounds one run's provider calls for late looks. Each look is one provider fetch, with up to a 30 s HTTP timeout, so ten keep a run inside the ten-minute interval even when the provider is down.
   - `const LATE_CHECK_ATTEMPTS = 3;` is how many failed calls a row gets before it is marked unanswered. A late charge is likeliest to be missed exactly when the provider is flaky, so one error must not spend the only look.

4. **`Payments_Sweeper.php`: choosing which rows to ask.** Add a private method:

   ```php
   private function late_checks( array $order_ids, int $threshold ): array
   ```

   - It reads each order with `wc_get_order()` and `Ledger::instance()->read()`, outside the lock (choosing only; the locked loop checks again).
   - It collects every row for which `Ledger::awaits_late_check()` is true and whose `updated_at_gmt` (falling back to `created_at_gmt`) is older than `$threshold`, using the same comparison as `run()`.
   - It returns `[ row id => (int) provider_refs.late_attempts ]`, sorted ascending by attempts with `asort()`. The sort is stable, so ties keep the index's oldest-modified order. It is cut to `self::LATE_CHECKS_PER_RUN` entries with `array_slice( ..., 0, self::LATE_CHECKS_PER_RUN, true )`.

   `run()` calls it once, after `$order_ids` is read, and passes the result into the per-order closure.

5. **`run()`: the look.** In the row loop, before the existing pending/authorized filter, when `Ledger::awaits_late_check( $row )`:

   1. If the row id is not a key of the chosen set, `continue` without a write.
   2. Resolve the handler the same way as `:136`.
      - With a handler, call `$handler->status( $row )` once.
      - With no handler, make no call and treat the row as spent unanswered (step 4).
   3. **The answer is an array.** The refs to add are `late_checked` set to `gmdate( 'c' )`.
   4. **The call returned a `WP_Error`.**
      - Compute `$tries = (int) ( $row['provider_refs']['late_attempts'] ?? 0 ) + 1`.
      - The refs to add are `late_attempts` set to `$tries`, and `late_checked` set to `'unanswered'` when `$tries >= self::LATE_CHECK_ATTEMPTS`, otherwise `null`.
      - Log the error with `Logger::log()` in the sweep's format: `'WCPOS payment sweep %s: late check: %s'`, with the row id and the error message.
      - The answer becomes an empty array.
      - With no handler, the refs are `late_checked` set to `'unanswered'` only, without `late_attempts`.
   5. Build the patch from the answer, adding the refs to its `provider_refs` and keeping any other `provider_refs` the answer carries.
      - Remove `event_id` from the patch (`unset( $patch['event_id'] )`). Add a one-line comment saying why: `apply_result()` returns early, with no write and no error, on an `event_id` the row has already seen, so the marker would never land and the row would stay indexed. A voided row takes no money from the answer, so that dedupe protects nothing here.
      - Write the patch with `$ledger->apply_result( $order, $row['id'], $patch, false )`.
   6. **If that write returns a `WP_Error`** (a refused transition, such as a `captured` or `authorized` answer):
      - Log it in the same format.
      - Write `array( 'provider_refs' => $patch['provider_refs'] )` with `apply_result()`, so the row keeps the charge reference and the marker, and its status does not change.
      - If that write did not return a `WP_Error` and the answer's `status` is `captured`, add one order note:

        ```php
        /* translators: 1: payment row uuid, 2: charged amount with currency. */
        __( 'WCPOS payment %1$s: the payment provider reports %2$s was captured after this payment was voided. It is not counted on this order: refund it at the provider, or record it on the order — needs attention.', 'woocommerce-pos' )
        ```

        Fill `%2$s` with the answer's `amount` and `currency`, each falling back to the row's.
   7. `continue`: the row never reaches the pending/authorized code below.

   The rest of the loop is unchanged.

6. **Never** change a voided row's status, amount or currency. Never call `intent()`, `void()` or `capture()` for these rows.

7. **Tests**, all in `Test_Payments_Sweeper.php`, with Arrange / Act / Assert comments and `assertSame` where it fits.

   **Setup:**
   - In `setUp()`, also register `Sweep_Test_Handler` under the key `device:sweep_test`, so a row with `capture_mode` `device` and `provider` `sweep_test` resolves to the fake. Do not register plain `device`.
   - Add one private helper:

     ```php
     private function voided_device_leg( int $age, array $refs = array() ): array
     ```

     It returns `leg()`'s `[ $order, $id ]` for a row with `status` `voided`, `capture_mode` `device`, `provider` `sweep_test`, and `provider_refs` `array( 'payment_intent' => 'pi_1' ) + $refs`.

   **The eleven tests (the ten from the combination table, plus the seen-event case):**

   - `test_sweeper_looks_once_at_a_stale_voided_device_row`
     - Arrange: `$patch` = `array( 'status' => 'voided' )`; age 600.
     - Before the run, the order id is in `Payment_Index::order_ids_with_live_legs( 50 )`.
     - After one run: `$calls` is `[ $id ]`, status is `voided`, `strtotime( late_checked )` is not false, and the order id is no longer in the index.
     - A second run leaves `$calls` at one entry.
   - `test_sweeper_late_check_lands_when_the_answer_repeats_a_seen_event`
     - Arrange: `voided_device_leg( 600 )`, then set the stored row's `seen_events` to `array( 'evt_seen' )` (seed directly through the order meta, the same way `leg()` backdates its stamps); `$patch` = `array( 'status' => 'voided', 'event_id' => 'evt_seen' )`.
     - After one run: one call, `late_checked` is set, and the order id has left the index.
   - `test_sweeper_stores_a_late_charge_on_a_voided_device_row`
     - Arrange: `$patch` = `array( 'status' => 'voided', 'provider_refs' => array( 'late_completion' => 'txn_1' ), 'events' => array( array( 'type' => 'late_charge' ) ) )`; age 600.
     - After the run:
       - `late_completion` is `'txn_1'` and `late_checked` is set;
       - `events` equals the patch's events;
       - `payment_intent` is still `'pi_1'`;
       - status, amount and currency equal the seeded row's.
   - `test_sweeper_notes_a_captured_answer_on_a_voided_device_row`
     - Arrange: age 600. Read the seeded row, then set `$patch` = `array( 'status' => 'captured', 'amount' => <row amount>, 'currency' => <row currency>, 'provider_refs' => array( 'charge' => 'ch_1' ) )`.
     - After one run:
       - status is `voided`, `charge` is `'ch_1'`, and `late_checked` is set;
       - exactly one order note contains `'was captured after this payment was voided'`.
     - A second run: `$calls` still has one entry, and there is still exactly one such note.
   - `test_sweeper_waits_for_a_fresh_voided_device_row`
     - Arrange: age 60.
     - After the run: `$calls` is empty, `late_checked` is absent, and the order id is still in the index.
   - `test_sweeper_late_check_retries_after_an_error`
     - Arrange: `$patch` = `new \WP_Error( 'test_down', 'Down' )`; age 600.
     - After run 1: one call, `late_attempts` is `1`, `late_checked` is absent, and the order id is still in the index.
     - Set `$patch` = `array( 'status' => 'voided' )`.
     - After run 2: two calls, `late_checked` is neither empty nor `'unanswered'`, and the order id has left the index.
   - `test_sweeper_late_check_ends_unanswered_after_three_errors`
     - Arrange: `WP_Error` patch; age 600.
     - After three runs: three calls, `late_attempts` is `3`, `late_checked` is `'unanswered'`, status is `voided`, and the order id has left the index.
     - A fourth run leaves three calls.
   - `test_sweeper_spends_the_look_when_no_handler_resolves`
     - Arrange: seed through `leg()` with `status` `voided`, `capture_mode` `device`, `provider` `no_such_provider` and `provider_refs` `array( 'payment_intent' => 'pi_1' )`; age 600.
     - After the run: `$calls` is empty, `late_checked` is `'unanswered'`, and `late_attempts` is absent.
   - `test_sweeper_late_checks_fewer_attempts_first`
     - Arrange:
       - ten `voided_device_leg( 600, array( 'late_attempts' => 1 ) )` rows, each order backdated with `backdate_modified( $order, time() - 7200 )`;
       - then one `voided_device_leg( 600 )`, its order backdated to `time() - 60`;
       - `WP_Error` patch.
     - After one run: `count( $calls )` is 10, and the fresh row's id is in `$calls`.
   - `test_sweeper_late_checks_at_most_ten_rows_per_run`
     - Arrange: eleven voided device legs, age 600; `$patch` = `array( 'status' => 'voided' )`.
     - After one run, `count( $calls )` is 10. After a second run, it is 11.
   - `test_sweeper_never_asks_about_a_voided_non_device_row`
     - Arrange: `leg( 600, array( 'status' => 'voided' ) )`, capture mode `sweep_test`.
     - The order id is not in the index, and after a run `$calls` is empty.

## Do not

- Add a table, column, option, transient, status, hook or filter. The marker and the counter are `provider_refs` keys, `late_checked` and `late_attempts`, and nothing else is added.
- Add a descriptor flag or any per-provider branching: every device provider gets the look.
- Add back-off, timers or locking beyond what is described.
- Touch failed rows, or any status other than voided.
- Call `Ledger::note_mismatch()` or make it public.
- Refactor or reformat code outside the change, or run phpcbf on whole files.
- Change public signatures, apart from adding `awaits_late_check()` and the two constants.
- Create plan, notes or scratch files.
- Commit or push.

## Pre-authorised actions

- Edit the in-scope files.
- Run the acceptance commands below.

## Budget

- Max non-test lines changed: 75
- Max total lines changed: 370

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
grep -c -e "const LATE_CHECKS_PER_RUN = 10;" -e "const LATE_CHECK_ATTEMPTS = 3;" includes/Payments/Contract/Payments_Sweeper.php   # prints 2
grep -c -e "function test_sweeper_looks_once_at_a_stale_voided_device_row" -e "function test_sweeper_stores_a_late_charge_on_a_voided_device_row" -e "function test_sweeper_notes_a_captured_answer_on_a_voided_device_row" -e "function test_sweeper_waits_for_a_fresh_voided_device_row" -e "function test_sweeper_late_check_retries_after_an_error" -e "function test_sweeper_late_check_ends_unanswered_after_three_errors" -e "function test_sweeper_spends_the_look_when_no_handler_resolves" -e "function test_sweeper_late_checks_fewer_attempts_first" -e "function test_sweeper_late_checks_at_most_ten_rows_per_run" -e "function test_sweeper_never_asks_about_a_voided_non_device_row" -e "function test_sweeper_late_check_lands_when_the_answer_repeats_a_seen_event" tests/includes/Payments/Contract/Test_Payments_Sweeper.php   # prints 11
git diff --stat   # only the three in-scope files
```

## Reviewer reruns (not for Codex)

```sh
# wp-env PHPUnit (the sandbox cannot run Docker)
~/.claude/bin/test-slot-run --wait 540 /Users/claude/.claude/jobs/a1d68413/tmp/run-tests.sh tests/includes/Payments/Contract/Test_Payments_Sweeper.php tests/includes/Payments/Contract/Test_Ledger.php
~/.claude/bin/test-slot-run --wait 540 /Users/claude/.claude/jobs/a1d68413/tmp/run-tests.sh tests/includes/Payments/Contract/Test_Ledger_Write.php tests/includes/Payments/Contract/Test_Settlement.php tests/includes/API/V2/Test_Payments_Controller.php
# phpcs on the two source files (wp-env tests-cli)
```

Mutations to run:
- no index clause;
- no grace check;
- an error spends the look at once;
- no `unanswered` end (retry forever);
- no sort by attempts;
- no per-run cap;
- no note on a captured answer;
- no marker-only write after a refused answer;
- the non-device guard removed;
- `event_id` kept in the patch.

## Environment

- Network: no
- Writable outside the worktree: none
- wp-env is not reachable from the sandbox, so PHPUnit is the reviewer's rerun.

## Output expected

End with the report format from ~/.codex/AGENTS.md (STATUS / CHANGED /
ACCEPTANCE / NOT DONE / QUESTIONS / NOTES / BEHAVIOUR CHANGES). If the spec is
ambiguous or wrong, stop and put the question under QUESTIONS. Do not guess.
