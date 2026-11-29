# Codex job spec: voided device sweep 2, phpcs on the attempts array

## Goal

`includes/Payments/Contract/Payments_Sweeper.php` has one phpcs error, at line 171: `WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound`. The cause is that line's `$refs = array( 'late_attempts' => $tries, 'late_checked' => ... );`, an associative array with two items written on one line. Rewrite that one statement as a multi-line array, in WordPress style:
- each item on its own line;
- a trailing comma after the last item;
- `=>` aligned.

Behaviour must not change.

## Stakes

This is formatting of a single statement. The logic stays the same.

## In scope (the only files you may edit)

- `includes/Payments/Contract/Payments_Sweeper.php`, only the `$refs = array( 'late_attempts' ...` statement in `run()`.

## Out of scope (do not edit)

- Every other line of that file.
- Every other file.

## Interfaces and constraints

- The keys, the values and their order stay exactly as they are now:
  - `'late_attempts' => $tries`
  - `'late_checked' => $tries >= self::LATE_CHECK_ATTEMPTS ? 'unanswered' : null`
- Keep the `$refs` variable name and the assignment's position in the `if ( is_wp_error( $patch ) )` branch.
- Re-align the neighbouring `$tries`, `$refs` and `$patch` assignments only if phpcs asks for it. Change nothing else.

## Do not

- Run phpcbf on the file.
- Commit or push.
- Create plan, notes or scratch files.

## Pre-authorised actions

- Edit the in-scope statement.
- Run the acceptance commands.

## Budget

- Max non-test lines changed: 8
- Max total lines changed: 8

If you are about to exceed either, STOP and report why instead of continuing.

## Acceptance criteria (runnable)

```sh
php -l includes/Payments/Contract/Payments_Sweeper.php
grep -c "'late_attempts' => \$tries," includes/Payments/Contract/Payments_Sweeper.php   # prints 1
git diff --stat   # only the in-scope file
```

## Reviewer reruns (not for Codex)

- phpcs (wp-env tests-cli) on `Payments_Sweeper.php` is clean.
- `Test_Payments_Sweeper.php` passes.

## Environment

- Network: no
- Writable outside the worktree: none

## Output expected

End with the report format from ~/.codex/AGENTS.md (STATUS / CHANGED /
ACCEPTANCE / NOT DONE / QUESTIONS / NOTES / BEHAVIOUR CHANGES).
