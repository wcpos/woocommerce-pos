# Codex job spec: voided device sweep 3, failed device rows get no late look

## Goal

The late look is for voided device rows only (spec 1: "Touch failed rows, or any status other than voided" is in its Do-not list). A mutation that widens `Ledger::awaits_late_check()` to `voided` or `failed` survives today, because no test seeds a failed device row. Add one test that pins this down.

## Stakes

Money path, test only. No source change.

## In scope (the only files you may edit)

- `tests/includes/Payments/Contract/Test_Payments_Sweeper.php`: add one test method, directly after `test_sweeper_never_asks_about_a_voided_non_device_row()`.

## Out of scope (do not edit)

- Every file under `includes/`.
- Every other test method and helper in that file.
- Every other file.

## Interfaces and constraints

Add:

```php
public function test_sweeper_never_late_checks_a_failed_device_row(): void
```

- **Arrange:**
  - Seed with `$this->leg( 600, array( ... ) )` using:
    - `status` `failed`
    - `failure_reason` `declined`
    - `capture_mode` `device`
    - `provider` `sweep_test`
    - `provider_refs` `array( 'payment_intent' => 'pi_1' )`
  - Keep the `[ $order, $id ]` it returns.
  - Assert the order id is not in `Payment_Index::order_ids_with_live_legs( 50 )`.
- **Act:** `( new Payments_Sweeper() )->run();`
- **Assert:**
  - `Sweep_Test_Handler::$calls` is `array()`.
  - `$this->row( $order, $id )['provider_refs']` has no `late_checked` key.
- Use `// Arrange.`, `// Act.` and `// Assert.` comments, as the neighbouring tests do. Write any associative array with more than one item one item per line, with trailing commas.

## Do not

- Change any source file.
- Change any other test.
- Run phpcbf.
- Commit or push.
- Create plan, notes or scratch files.

## Pre-authorised actions

- Edit the in-scope file as described.
- Run the acceptance commands.

## Budget

- Max non-test lines changed: 0
- Max total lines changed: 30

If you are about to exceed either, STOP and report why instead of continuing.

## Acceptance criteria (runnable)

```sh
php -l tests/includes/Payments/Contract/Test_Payments_Sweeper.php
grep -c "function test_sweeper_never_late_checks_a_failed_device_row(): void" tests/includes/Payments/Contract/Test_Payments_Sweeper.php   # prints 1
git diff --stat   # only the in-scope file
```

## Reviewer reruns (not for Codex)

- `Test_Payments_Sweeper.php` passes.
- The `status_filter_widened_to_failed` mutation fails the new test.

## Environment

- Network: no
- Writable outside the worktree: none

## Output expected

End with the report format from ~/.codex/AGENTS.md (STATUS / CHANGED /
ACCEPTANCE / NOT DONE / QUESTIONS / NOTES / BEHAVIOUR CHANGES).
