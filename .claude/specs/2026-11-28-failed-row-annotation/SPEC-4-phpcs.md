# Codex job spec — failed-row annotation 4: phpcs on the parked-path test

## Goal

`test_failed_row_refuses_a_parked_captured_patch()` (from spec 3, `tests/includes/Payments/Contract/Test_Ledger.php` around lines 977-1002) has 9 phpcs errors. All of them are in its `update_option( 'wcpos_pending_settlements', array( $row['id'] => array( ...` call (lines 982-991): array-opener and closer spacing, one argument per line, a missing trailing comma. Reformat that one call so those lines are phpcs-clean. Behaviour must not change.

## Stakes

This is formatting of a test only.

## In scope (the only files you may edit)

- `tests/includes/Payments/Contract/Test_Ledger.php`, only the body of `test_failed_row_refuses_a_parked_captured_patch()`.

## Out of scope (do not edit)

- Every other function in that file, including its existing phpcs violations elsewhere.
- Every other file.

## Interfaces and constraints

- Build the option value in a local `$parked` variable, written as a multi-line array in WordPress style: each item on its own line, trailing commas, `=>` aligned.
- Then call `update_option( 'wcpos_pending_settlements', $parked, false );` on one line.
- The keys and values stay exactly as they are now: `$row['id']` => `'patch'` (status `'captured'`, amount `$row['amount']`, currency `$row['currency']`, provider_refs `array( 'charge' => 'txn_x' )`, event_id `'evt_parked'`) and `'parked_at'` => `time()`.
- Do not touch the Act or Assert sections.

## Do not

- Run phpcbf on the whole file: it would reformat 60-odd pre-existing violations outside scope.
- Commit or push.
- Create plan, notes or scratch files.

## Pre-authorised actions

- Edit the in-scope function.
- Run the acceptance commands.

## Budget

- Max non-test lines changed: 0
- Max total lines changed: 30

If you are about to exceed either, STOP and report why instead of continuing.

## Acceptance criteria (runnable)

- `php -l tests/includes/Payments/Contract/Test_Ledger.php` exits 0.
- `grep -c "update_option( 'wcpos_pending_settlements', \$parked, false );" tests/includes/Payments/Contract/Test_Ledger.php` prints 1.
- `git diff --stat` lists only the in-scope file.

## Reviewer reruns (not for Codex)

- phpcs (wp-env tests-cli) reports nothing on the function's lines.
- `Test_Ledger.php` passes; the `no_status_guard` mutation still fails the test.

## Environment

- Network: no
- Writable outside the worktree: none

## Output expected

End with the report format from ~/.codex/AGENTS.md (STATUS / CHANGED /
ACCEPTANCE / NOT DONE / QUESTIONS / NOTES / BEHAVIOUR CHANGES).
