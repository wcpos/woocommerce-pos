# Codex job spec: no correction note when the line total did not move

## Goal

Commit 8c54870b3 adds a correction entry in `Selling_Guard::judge_prices()` for every line the guard restores
on an unpaid sale. A refusal that leaves the line total unchanged (a refused `regular_price` change at the
same price, for example) then writes a note like "rang 1 × X at $10.00; … kept the store price $10.00".
That note explains no balance and reads as noise. Add a correction entry only when the refused amount and
the kept total differ.

## Stakes

Notes only; no money, totals or status change. A wrong skip only loses an explanatory note.

## In scope (the only files you may edit)

- `includes/Services/Selling_Guard.php`
- `tests/includes/Sync/Test_Rest_Dispatch_Selling_Permissions.php`

## Out of scope (do not edit)

- `includes/API/V2/Writers/Order_Writer.php`, `includes/Services/Order_Notes.php`
- Every other file

## Context

- In `judge_prices()`, the block added by 8c54870b3 is `if ( is_numeric( $amount ) ) { … $corrections[] = … }`.
- `self::cmp( $a, $b ): int` (`Selling_Guard.php:891`) compares two numeric values in minor units and returns
  -1, 0 or 1.
- Test helpers are as used by the seven `correction` tests at the end of
  `tests/includes/Sync/Test_Rest_Dispatch_Selling_Permissions.php`: `make_pos_order`, `first_item`,
  `pos_line( $item_id, $price, $regular, $qty )`, `push_update`, `deny`, `refusal( $cap, $kept )`.

## Interfaces and constraints

1. Change the condition to
   `if ( is_numeric( $amount ) && 0 !== self::cmp( $amount, $forward['line_items'][ $i ]['total'] ) )`.
   Change nothing else in production code.
2. Append one test:
   `test_selling_regular_price_correction_at_same_total_writes_no_correction_note`.
   Use `make_pos_order( 'pos-open', 1 )` (price 10, regular 10), `deny( self::PRICES )`, and push
   `pos_line( $item_id, '10', '12', 1 )`. Assert, in this order:
   - status 200;
   - `array( $this->refusal( self::PRICES, false ) )` equals the ack's `refused`;
   - the subtotal is `10.00`;
   - 0 order notes contain ` rang `.

## Do not

- Change any other test, the note text, the ack or any amount
- Refactor or reformat code outside the change
- Create plan, notes or scratch files
- Commit or push

## Pre-authorised actions

- Edit the in-scope files listed above
- Run the acceptance commands below

## Budget

- Max non-test lines changed: 4
- Max total lines changed: 30

If you are about to exceed either, STOP and report why instead of continuing.
Run every acceptance command in the foreground and wait for its exit code.

## Acceptance criteria (runnable)

wp-env is already running for this worktree. Write the binary path out literally.

```sh
test-slot-run --wait 600 /Users/claude/.claude/jobs/0ee1b0b5/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Sync/Test_Rest_Dispatch_Selling_Permissions.php
/Users/claude/.claude/jobs/0ee1b0b5/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpcs includes/Services/Selling_Guard.php
```

The first must show 81 tests, all passing. If the new test shows the push is *not* refused (the ack's
`refused` is empty), stop and report it under QUESTIONS rather than changing the scenario.

## Reviewer reruns (not for Codex)

- Mutation: drop the `cmp` clause and confirm the new test fails.

## Environment

- Network: yes (Docker socket for wp-env)
- Writable outside the worktree: `~/.wp-env`
- wp-env running for this worktree, composer deps installed; do not start, stop or destroy it.

## Output expected

End with the report format from ~/.codex/AGENTS.md (STATUS / CHANGED / ACCEPTANCE / NOT DONE / QUESTIONS /
NOTES / BEHAVIOUR CHANGES).
