# Codex job spec — book a refund's unallocated remainder by its destination and the order's method

## Goal

`Session_Figures::tender_rows()` books whatever part of a session refund is not covered by a succeeded
ledger allocation (the *remainder*) as `pos_cash` / `cash`, so it always debits the drawer. A till refund
of a `pos_card` order with no ledger rows (a pre-2.0 order), where the cashier chose "manual" or
"original method", therefore shows the drawer 20.00 short when no cash left it. After this job the
remainder is booked by one rule, and the late-allocation writer in `Fiscal_Record_Writers` uses the same
rule for its counter-leg.

The rule (ruled by the front desk on 2026-12-07; D = the refund's `_pos_refund_destination` meta, which
Pro writes on every till refund; P = the parent order's `get_payment_method()`; kind(P) =
`Descriptor_Builder::resolve_kind()` of P's registered gateway, `other` when P is not registered):

| D | P | Remainder tender |
|---|---|---|
| `manual` or `original_method` | non-empty, kind(P) ≠ `cash` | `method_id` = P, `kind` = kind(P) |
| anything else, missing, or P empty, or kind(P) = `cash` | — | `method_id` = `pos_cash`, `kind` = `cash` (today's row) |

## Stakes

Money path: drawer expected cash, per-method closure figures and fiscal late-refund records.
A wrong rule misstates the drawer on every closure that holds such a refund. The rule above is fixed:
do not refine it. Every refund that has no `_pos_refund_destination` meta must produce byte-identical
tender rows to today (same keys, same key order, same values), so its `allocation_version` hash does
not change.

### Combination table (every row is a test named here)

Order total 50.00, refund 20.00. Split orders: cash row 30.00 plus card row 20.00, refund 25.00.
Drawer = `100 − expected()['cash']` (the fixture's counted float is 100). Per method =
`payment_methods()[key]['refunds']`, listing only keys whose refunds are non-zero.
"Alloc" = the succeeded allocations written on the ledger rows for this refund.

| Cell | P | Ledger rows | D | Alloc | Drawer | Per method |
|---|---|---|---|---|---|---|
| 1 | pos_card | card 50 | cash | — | 20 | cash 20 |
| 2 | pos_card | card 50 | manual | card 20 | 0 | card 20 |
| 3 | pos_card | card 50 | original_method | card 20 | 0 | card 20 |
| 4 | pos_card | card 50 | (none) | card 20 | 0 | card 20 |
| 5 | pos_card | — | cash | — | 20 | cash 20 |
| 6 | pos_card | — | manual | — | 0 | card 20 |
| 7 | pos_card | — | original_method | — | 0 | card 20 |
| 8 | pos_card | — | (none) | — | 20 | cash 20 |
| 9 | pos_cash | cash 50 | cash | cash 20 | 20 | cash 20 |
| 10 | pos_cash | cash 50 | manual | cash 20 | 20 | cash 20 |
| 11 | pos_cash | cash 50 | original_method | cash 20 | 20 | cash 20 |
| 12 | pos_cash | cash 50 | (none) | cash 20 | 20 | cash 20 |
| 13 | pos_cash | — | cash | — | 20 | cash 20 |
| 14 | pos_cash | — | manual | — | 20 | cash 20 |
| 15 | pos_cash | — | original_method | — | 20 | cash 20 |
| 16 | pos_cash | — | (none) | — | 20 | cash 20 |
| 17 | pos_card | cash 30, card 20 | cash | cash 25 | 25 | cash 25 |
| 18 | pos_card | cash 30, card 20 | manual | card 20, cash 5 | 5 | card 20, cash 5 |
| 19 | pos_card | cash 30, card 20 | original_method | card 20, cash 5 | 5 | card 20, cash 5 |
| 20 | pos_card | cash 30, card 20 | (none) | card 20, cash 5 | 5 | card 20, cash 5 |
| 25 | bacs | — | manual | — | 0 | bacs 20 |
| 26 | cod | — | manual | — | 20 | cash 20 |
| 27 | stripe_terminal (not registered) | — | original_method | — | 0 | stripe_terminal 20 |
| 28 | pos_card | card 50 | manual | card 20 **pending** (not succeeded) | 0 | card 20 |
| 30 | pos_card | — | store_credit (unknown value) | — | 20 | cash 20 |
| 31 | '' (no payment method) | — | manual | — | 20 | cash 20 |

Split orders with no ledger (cells 21-24) cannot happen: an order without ledger rows has one payment
method, so it is one of cells 5-8 or 13-16. No test.

Cells 1-31 live in the data provider of `test_refund_remainder_follows_destination_and_order_method`
(new file, below). The late-allocation cells R1-R3 are tests in `Test_Closure_Write_Race.php`.

| Cell | Case | Expected |
|---|---|---|
| R1 | pos_card sale, refund 10 with D = manual, closure counts it (remainder booked to card), then a succeeded allocation of 10 lands on the card payment after the close | `handle_allocation()` writes **no** `late_refund` record (same tender, nothing moved) |
| R2 | sale paid 50 cash + 50 card, order P = pos_card, refund 10 with D = manual and no allocation, closure counts it (remainder card), then an allocation of 10 lands on the **cash** payment after the close | exactly one `late_refund` record, payload kind `reallocation`, `tender_rows` = cash-kind leg −10 and a counter-leg with `method_id` `pos_card`, `kind` `card`, +10; `expected_delta` has cash −10 and card +10 (compare with `Money::minor`) |
| R3 | the existing `reallocation_fixture()` (pos_card sale, refund with **no** D) | the reallocation's counter-leg is still `method_id` `pos_cash`, `kind` `cash` |

## In scope (the only files you may edit)

- `includes/Services/Session_Figures.php`
- `includes/Services/Fiscal_Record_Writers.php`
- `tests/includes/Services/Test_Session_Figures_Refund_Remainder.php` (new)
- `tests/includes/Services/Test_Closure_Write_Race.php`

## Out of scope (do not edit)

- `includes/Services/Closure_Store.php` (its `refund_tender_rows()` call follows the change by itself)
- `includes/Services/Receipt_Data_Builder.php`, `includes/Payments/**`, `includes/API/**`
- Every other test file, fixture trait and helper (`Closure_Test_Fixture.php`, `Ledger_Seed`): read them, do not change them
- `CHANGELOG.md`, `readme.txt`, `languages/*`, lockfiles, CI config, docs

## Context

- `includes/Services/Session_Figures.php`:
  - `tender_rows()` at 756-775 (private static) is called from `refund_versions()` (~517), `refund_tender_rows()` (~747) and `refunds()` (~823).
  - `refund_records()` (~882-926) loads each refund. Read the destination meta there.
  - `refund_parent_rows()` (~834-875) loads each parent order once per instance and memoises its slim ledger in `$this->memo['refund_parents']`. Do not change that array's shape.
  - `tender_key()` (~686) maps a row to its drawer/report key.
  - Docblocks that say the remainder is cash: `terms()` (~99-104), `refund_tender_rows()` (~733) and `tender_rows()`.
- `includes/Services/Fiscal_Record_Writers.php`:
  - `handle_allocation()` (~1073). Its early return `'cash' === ( $row['kind'] ?? '' )` assumes the remainder was cash: "cash to cash is no shift at all".
  - `record_reallocation()` (~1383-1448). Its counter-leg is hard-coded at ~1414-1417 (`$cash['method_id'] = 'pos_cash'; $cash['kind'] = 'cash';`), and its docblock says "non-cash allocation".
- `includes/Payments/Contract/Descriptor_Builder.php`: `Descriptor_Builder::instance()->gateway( string $id ): ?WC_Payment_Gateway` (line 82) and `Descriptor_Builder::resolve_kind( WC_Payment_Gateway $gateway ): string` (line 92). Use both as they are.
- Test patterns to copy:
  - `tests/includes/Services/Test_Session_Figures.php::test_refund_figures_skip_a_malformed_allocation_in_the_parent_ledger` (line ~77) seeds ledger rows with `Ledger_Seed::rows()`, creates a `WC_Order_Refund` by hand with `_wcpos_session`, then writes allocations into the rows through `Ledger::META_KEY` / `Ledger::to_wire`.
  - `Closure_Test_Fixture::closure_session( null, 'open' )` gives a session with `counted_float` 100.
  - `Test_Closure_Write_Race.php` has `sale()`, `pay()`, `refund()`, `allocate()`, `counting()`, `closure_fields()`, `reallocation_fixture()`, `row()` and `records()`. See `test_allocation_register_lock_busy_schedules_retry_that_writes_reallocation` (~1169) for how a reallocation is asserted.

## Interfaces and constraints

1. `Session_Figures`: add
   ```php
   /** Pro's till-refund destination (cash, manual or original_method), written by its Refund_Audit_Meta. */
   public const REFUND_DESTINATION_META = '_pos_refund_destination';

   /** The tender a refund's unallocated remainder is booked to. */
   public static function remainder_tender( string $destination, string $payment_method ): array
   ```
   It returns `array( 'method_id' => …, 'kind' => … )` by the rule in Goal. kind(P) is `Descriptor_Builder::resolve_kind( $gateway )` when `Descriptor_Builder::instance()->gateway( $payment_method )` is not null, otherwise `'other'`.
2. `tender_rows()` takes a fourth parameter, `array $remainder`. The remainder row keeps today's keys in today's order (`method_id`, `kind`, `amount`, `refund_id`), with `method_id` and `kind` taken from `$remainder`. Nothing else in it changes.
3. `refund_records()` adds `'destination' => (string) $refund->get_meta( self::REFUND_DESTINATION_META, true )` to each record.
4. `refund_parent_rows()` also memoises the parent's payment method, as a string (`''` when the order could not be read), in `$this->memo['refund_parent_methods'][ $parent_id ]`. `refund_versions()` and `refunds()` pass `self::remainder_tender( $record['destination'], <that memo> )` to `tender_rows()`. Read the memo only after `refund_parent_rows()` has run for that parent. A small private helper is fine.
5. `refund_tender_rows()` keeps its public signature. It reads D from the refund's meta and P from the parent order: it already loads the parent when `$ledger_rows` is null, and when the rows are passed in it loads the parent only for P (`''` if missing; do not throw on that path).
6. `Fiscal_Record_Writers`:
   - In `handle_allocation()`, replace the early-return test `'cash' === ( $row['kind'] ?? '' )` with: the row's `Session_Figures::tender_key()` equals the `tender_key()` of the remainder tender for this refund and parent order. Use a private helper that calls `Session_Figures::remainder_tender( (string) $refund->get_meta( Session_Figures::REFUND_DESTINATION_META, true ), $order->get_payment_method() )`.
   - In `record_reallocation()`, the counter-leg takes `method_id` and `kind` from that same helper (using the refund read under the locks) instead of `pos_cash` / `cash`. You may rename `$cash` to `$counter`.
7. Reword the docblocks and comments named in Context so they say the remainder follows the refund's destination and the order's payment method. Do not leave the word "cash" where it is no longer true.

## Do not

- Change the rule, add cases to it, or read anything but D and P (no allocations, no ledger kinds, no settings)
- Add a hook, filter, option, setting, capability, meta key write or table
- Change `attributed_allocations()`, `tender_key()`, `refund_versions()` hashing inputs other than the remainder row, `stamp()`, or any public signature
- Touch `Closure_Store`, `Receipt_Data_Builder` or Pro-facing code
- Refactor or reformat code outside the change
- Create plan, notes or scratch files; commit or push

## Pre-authorised actions

- Edit the in-scope files and create the new test file
- Run the acceptance commands below (wp-env is already running; do not start, stop or destroy it)

## Budget

- Max non-test lines changed: 110
- Max total lines changed: 650

If you are about to exceed either, STOP and report why instead of continuing.
Splitting the work across more files does not raise the budget.
The budget is a stop rule, not a target. Never strip tests, comments or formatting to fit.
Run every acceptance command in the foreground and wait for its exit code.

## Tests to add

### `tests/includes/Services/Test_Session_Figures_Refund_Remainder.php` (new)

Class `Test_Session_Figures_Refund_Remainder extends WCPOS_REST_Unit_Test_Case`, `use Closure_Test_Fixture;`, namespace `WCPOS\WooCommercePOS\Tests\Services`, with file and class docblocks like its neighbours.

- `test_refund_remainder_follows_destination_and_order_method( string $method, array $ledger, ?string $destination, string $refund, array $allocations, string $drawer, array $per_method )`, with `@dataProvider remainder_cells` and a provider keyed `'cell 1'` … `'cell 31'` holding every table row above.
  - Arrange: `closure_session( null, 'open' )`; a `WC_Order` with `created_via` `woocommerce-pos`, `set_payment_method( $method )` and total 50. Do **not** put `_wcpos_session` on the order. Give the ledger rows (`status` `captured`) a `session_id` of a fresh `wp_generate_uuid4()`, so their sales stay out of this session. Add a hand-built `WC_Order_Refund` (parent, amount, `_wcpos_session` = session id, and `_pos_refund_destination` only when `$destination` is not null). Write the allocations onto the rows as in the malformed-allocation test, with status `succeeded` except cell 28 (`pending`). Call `Order_Meta_Store::forget()` on both ids.
  - Assert: `Money::minor( '100' ) - Money::minor( $drawer )` === `Money::minor( $figures->expected()['cash'] )`. Then the non-zero refunds of `payment_methods()`, as `key => Money::minor( refunds )`, `ksort`ed, `assertSame` the expected map converted the same way.
- `test_remainder_tender_for_missing_destination_is_todays_cash_row`: `Session_Figures::remainder_tender( '', 'pos_card' )` === `array( 'method_id' => 'pos_cash', 'kind' => 'cash' )`.

### `tests/includes/Services/Test_Closure_Write_Race.php`

Add R1, R2 and R3 from the table: `test_allocation_on_remainder_tender_after_close_writes_no_reallocation`, `test_allocation_on_cash_after_card_remainder_close_writes_reallocation_to_card` and `test_reallocation_counter_leg_without_destination_stays_cash`.
- Build them from the existing helpers. Set D with `update_meta_data( '_pos_refund_destination', 'manual' )` and `save_meta_data()` on the refund before the close.
- Set P with `set_payment_method()` and `save()` on the order before the refund.
- Call `Fiscal_Record_Writers::instance()->handle_allocation( $order, $row, $refund, '10.00' )` directly, as the existing tests do.

## Acceptance criteria (runnable)

```sh
/Users/claude/.claude/jobs/6aeb525c/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Services/Test_Session_Figures_Refund_Remainder.php
/Users/claude/.claude/jobs/6aeb525c/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Services/Test_Closure_Write_Race.php
/Users/claude/.claude/jobs/6aeb525c/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Services/Test_Session_Figures.php
/Users/claude/.claude/jobs/6aeb525c/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' cli -- vendor/bin/phpcs includes/Services/Session_Figures.php includes/Services/Fiscal_Record_Writers.php
```

## Reviewer reruns (not for Codex)

```sh
vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Services --test-suffix .php
vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/API --test-suffix .php
```

## Environment

- Network: yes, to reach the local wp-env containers (Docker)
- Writable outside the worktree: `~/.wp-env/wp-env-session-figures-remainder-4d9e62dd`
- wp-env is running for this worktree (WooCommerce 11.3.1, composer vendor installed); do not start or stop it

## Output expected

End with the report format from ~/.codex/AGENTS.md (STATUS / CHANGED / ACCEPTANCE / NOT DONE / QUESTIONS /
NOTES / BEHAVIOUR CHANGES). If the spec is ambiguous or wrong, stop and put the question under QUESTIONS.
