# Codex job spec: correction-note dedupe must normalise both sides

## Goal

`Order_Notes::add_selling_correction_note()` skips a note that is already on the order. The loop normalises
the stored note (`html_entity_decode( wp_strip_all_tags( $note->content ), ENT_QUOTES, 'UTF-8' )`) but compares
it with the raw `$text`. WordPress stores a `display_name` such as `Tom & Jerry` as `Tom &amp; Jerry`, so
`$text` contains `&amp;`, the normalised stored note contains `&`, and they never match. Every repeat push of
the same edit then adds another note. The fix is to normalise both sides the same way.

## Stakes

Notes only; no money, totals or status change. A wrong match loses a note. A missed match adds a duplicate note.

## In scope (the only files you may edit)

- `includes/Services/Order_Notes.php`
- `tests/includes/Sync/Test_Rest_Dispatch_Selling_Permissions.php`

## Out of scope (do not edit)

- `includes/Services/Selling_Guard.php`, `includes/API/V2/Writers/Order_Writer.php`
- Every other file

## Context

- In `add_selling_correction_note()` the dedupe is the `foreach ( $notes as $note )` loop just before
  `$order->add_order_note( $text, 0, true );`.
- Test helpers are those used by the `correction` tests at the end of the test file:
  - `make_pos_order( 'pos-open', 1, '12', '12' )`, `first_item`;
  - `pos_line( $item_id, '11', '12', 1 )`, `push_update`;
  - `deny( self::DISCOUNTS )`, `notes_starting( $order_id, $prefix )`;
  - `correction_note( $cashier, $qty, $item, $refused, $kept, $words )`.
- `test_selling_price_correction_repeat_push_adds_no_second_note` is the model for the new test.

## Interfaces and constraints

1. Normalise `$text` with the same expression as the stored note, once, before the loop. Compare the two
   normalised strings. Keep the text that is added and returned (`$text`) exactly as it is today. Change
   nothing else in production code.
2. Append one test:
   `test_selling_price_correction_repeat_push_with_entity_in_cashier_name_adds_no_second_note`.
   - Arrange: set the current user's `display_name` to `Tom & Jerry` with `wp_update_user()`, then re-read the
     user so the stored (escaped) name is used. Deny discounts, on an order with price 12.
   - Act: push the same `11` line three times.
   - Assert: all three responses are status 200, and exactly 1 order note on the order contains ` rang `.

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
- Max total lines changed: 35

If you are about to exceed either, STOP and report why instead of continuing.
Run every acceptance command in the foreground and wait for its exit code.

## Acceptance criteria (runnable)

wp-env is already running for this worktree. Write the binary path out literally.

```sh
test-slot-run --wait 600 /Users/claude/.claude/jobs/0ee1b0b5/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Sync/Test_Rest_Dispatch_Selling_Permissions.php
/Users/claude/.claude/jobs/0ee1b0b5/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpcs includes/Services/Order_Notes.php
```

The first must show 82 tests, all passing. If `wp_update_user()` does not store the name escaped, so the new
test passes without the fix, stop and report it under QUESTIONS rather than changing the scenario.

## Reviewer reruns (not for Codex)

- Mutation: revert the production change and confirm the new test fails.

## Environment

- Network: yes (Docker socket for wp-env)
- Writable outside the worktree: `~/.wp-env`
- wp-env running for this worktree, composer deps installed; do not start, stop or destroy it.

## Output expected

End with the report format from ~/.codex/AGENTS.md (STATUS / CHANGED / ACCEPTANCE / NOT DONE / QUESTIONS /
NOTES / BEHAVIOUR CHANGES).
