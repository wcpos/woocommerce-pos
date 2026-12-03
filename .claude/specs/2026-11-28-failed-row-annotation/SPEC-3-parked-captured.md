# Codex job spec — failed-row annotation 3: a parked captured patch stays refused

## Goal

The independent review of #2865 found one gap. The status guard in `Ledger::confirm()`'s failed branch (`'failed' === ( $patch['status'] ?? 'failed' )`) does work only on the parked path: `drain_parked()` calls `confirm()` directly, without `apply_result()`'s transition check. No test reaches that path, so deleting the guard passes every test. Add one test that drains a parked `captured` confirmation onto a failed row and proves the row is unchanged.

## Stakes

This is a test only, with no source change. It pins the front desk's rule "a captured patch stays refused" on the one path where the guard is the only thing refusing it.

## In scope (the only files you may edit)

- `tests/includes/Payments/Contract/Test_Ledger.php`

## Out of scope (do not edit)

- `includes/Payments/Contract/Ledger.php`
- `includes/Payments/Contract/Settlement.php`
- `tests/Helpers/Ledger_Seed.php`
- Every other file.

## Context

- `test_failed_row_refuses_a_captured_patch()` sits at `Test_Ledger.php:954`. The new test goes directly after it.
- The private helper `failed_row( \WC_Order $order ): array` (line ~4182) seeds a failed `pos_cash` row of `'20.00'` with `failure_reason` `'declined_or_cancelled'`, `events` `array( array( 'type' => 'declined' ) )` and `provider_refs` `array( 'reader' => 'sn-1' )`, and returns the stored row.
- Parked confirmations live in the option `wcpos_pending_settlements`, shaped `array( <payment id> => array( 'patch' => <patch>, 'parked_at' => <unix time> ) )`. `Test_Settlement.php:165` seeds it with `update_option( 'wcpos_pending_settlements', <entries>, false )`.
- `Ledger::instance()->drain_parked( \WC_Order $order, string $payment_id )` (`Ledger.php:1152`) is public. It applies the parked patch for that id through `confirm()` and removes the entry. It returns `true` or a `WP_Error`.
- `Settlement::instance()->parked( string $payment_id ): ?array` returns the parked patch, or null when there is none.

## Interfaces and constraints

Add exactly one test, with a one-line docblock and Arrange / Act / Assert comments:

```php
	/** A parked captured confirmation drained onto a failed payment changes nothing. */
	public function test_failed_row_refuses_a_parked_captured_patch(): void {
```

- Arrange:
  - `$order = $this->create_pos_order();` and `$row = $this->failed_row( $order );`
  - `update_option( 'wcpos_pending_settlements', array( $row['id'] => array( 'patch' => array( 'status' => 'captured', 'amount' => $row['amount'], 'currency' => $row['currency'], 'provider_refs' => array( 'charge' => 'txn_x' ), 'event_id' => 'evt_parked' ), 'parked_at' => time() ) ), false );`
- Act: `Ledger::instance()->drain_parked( wc_get_order( $order->get_id() ), $row['id'] );` (do not assert on its return value).
- Assert:
  - `$stored = Ledger::instance()->find( wc_get_order( $order->get_id() ), $row['id'] );`
  - For each of `status`, `failure_reason`, `amount`, `events` and `provider_refs`, `assertSame( $row[ $field ], $stored[ $field ], $field )`. Use the same `foreach` shape as `test_failed_row_refuses_a_captured_patch`.
  - `assertNull( \WCPOS\WooCommercePOS\Payments\Contract\Settlement::instance()->parked( $row['id'] ) )`, so the entry was really drained and the assertion above is not vacuous. If the file already has a `use` line for `Settlement`, use the short name.

## Do not

- Change any other test, data provider or helper.
- Add helpers.
- Commit or push.
- Create plan, notes or scratch files.

## Pre-authorised actions

- Edit the in-scope file.
- Run the acceptance commands.

## Budget

- Max non-test lines changed: 0
- Max total lines changed: 30

If you are about to exceed either, STOP and report why instead of continuing.

## Acceptance criteria (runnable)

- `php -l tests/includes/Payments/Contract/Test_Ledger.php` exits 0.
- `grep -c "function test_failed_row_" tests/includes/Payments/Contract/Test_Ledger.php` prints 5.
- `git diff --stat` lists only the in-scope file.

## Reviewer reruns (not for Codex)

- `Test_Ledger.php` under wp-env, all passing.
- The mutation `no_status_guard` (`if ( true && ( $patch['amount']`) now fails the new test.
- The mutation that drops `return null;` from the failed branch also fails it.

## Environment

- Network: no
- Writable outside the worktree: none

## Output expected

End with the report format from ~/.codex/AGENTS.md (STATUS / CHANGED /
ACCEPTANCE / NOT DONE / QUESTIONS / NOTES / BEHAVIOUR CHANGES).
