# Codex job spec: correction note on a create push

## Goal

The selling guard corrects a refused line price on a create push the same way as on an update
(`Order_Writer::prepare_create` calls `Selling_Guard::judge( null, $forward, false, … )`, so a create is
always judged as an open sale). Since commit 8c54870b3, an update writes a hidden correction note and a log
line for each correction (`report_selling_corrections`). A create still writes nothing, so the store corrects
the price silently. Ruling (front desk, 16 Dec): "the store never corrects a price silently". Write the same
note and log line on a create, after the identity proof, next to the creation note.

## Stakes

Notes and log lines only; no money, totals, status, ack or stored data change. A missed note loses an
explanation. A duplicate note is noise.

## In scope (the only files you may edit)

- `includes/API/V2/Writers/Order_Writer.php`
- `tests/includes/Sync/Test_Rest_Dispatch_Selling_Permissions.php`

## Out of scope (do not edit)

- `includes/Services/Selling_Guard.php`, `includes/Services/Order_Notes.php`, `includes/API/V2/Write_Controller.php`,
  `includes/Sync/Create_Identity.php`, `includes/Interfaces/*`, `includes/API/V2/Writers/Null_Writer.php`
- Every other file

## Context

- `Write_Controller::apply_create()` uses one writer instance for the whole create. The order is:
  - `$writer->prepare_create(…)`;
  - `$writer->forward(…)`;
  - `Create_Identity::stamp(…, $writer)`, which calls `$writer->after_create()` and then, after the identity
    proof, `$writer->after_identity( $new_id, $payload )`.
- `Order_Writer::after_identity()` stamps the audit and adds the creation note.
- `Order_Writer` already carries per-request state in a private property (`$late_provenance_refusals`).
- `report_selling_corrections( int $id, array $corrections )` writes the note and the log line for each entry,
  and returns early when the list is empty.
- Test helpers, as used by `test_selling_price_below_catalogue_on_create_without_discount_permission_is_priced_from_the_catalogue`:
  - `product( $price )`, `catalogue_line( $product, $price )`, `uuid_meta()`;
  - `push_envelope( 'create', $payload )`, `deny( self::DISCOUNTS )`, `deny_all()`;
  - `correction_note( $cashier, $qty, $item, $refused, $kept, $words )`, `notes_starting( $order_id, $prefix )`, `capture_log`.
- A create returns status 201, and the new order id is in `$response->get_data()['document']['id']`.

## Interfaces and constraints

1. Add a private array property, with a docblock, holding the create's corrections. In `prepare_create()` set it
   to `$judged['corrections'] ?? array()` right after the `is_wp_error( $judged )` check. In `after_identity()`,
   after the creation-note block, call `$this->report_selling_corrections( $id, <property> )`, then reset the
   property to `array()`. Change nothing else in production code: no interface change, no context key, no
   change to `after_recovery()` or the born-twice path.
2. Append three tests:
   - `test_selling_price_correction_on_create_writes_one_note_and_one_log_line`: `product( '10' )`,
     `deny( self::DISCOUNTS )`, create with `catalogue_line( $product, '7' )`. Assert:
     - status 201;
     - exactly one note equal to
       `correction_note( <current display_name>, '1', $product->get_name(), '$7.00', '$10.00', 'discounts' )`;
     - that note has `customer_note` false;
     - exactly one captured log line starting with `sprintf( 'WCPOS order #%d: ', $order_id )` followed by that text.
   - `test_selling_create_with_nothing_refused_writes_no_correction_note`: `product( '10' )`,
     `deny( self::DISCOUNTS )`, create with `catalogue_line( $product )`. Assert status 201, no `refused` key in
     the response, and 0 order notes containing ` rang `.
   - `test_selling_price_correction_repeat_push_with_ampersand_and_quote_in_item_name_adds_no_second_note`:
     `make_pos_order( 'pos-open', 1, '12', '12' )`, then set the first item's name to `Fish & "Chips"` and save
     the item. `deny( self::DISCOUNTS )`, then push the same `pos_line( $item_id, '11', '12', 1 )` update twice.
     Assert both responses are status 200, and exactly 1 order note contains ` rang `.
   Use Arrange / Act / Assert comments as in the existing tests.

## Do not

- Change any other test, the note text, the ack or any amount
- Refactor or reformat code outside the change
- Create plan, notes or scratch files
- Commit or push

## Pre-authorised actions

- Edit the in-scope files listed above
- Run the acceptance commands below

## Budget

- Max non-test lines changed: 14
- Max total lines changed: 110

If you are about to exceed either, STOP and report why instead of continuing.
Run every acceptance command in the foreground and wait for its exit code.

## Acceptance criteria (runnable)

wp-env is already running for this worktree. Write the binary path out literally.

```sh
test-slot-run --wait 600 /Users/claude/.claude/jobs/0ee1b0b5/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Sync/Test_Rest_Dispatch_Selling_Permissions.php
/Users/claude/.claude/jobs/0ee1b0b5/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpcs includes/API/V2/Writers/Order_Writer.php
```

The first must show 85 tests, all passing. If the create test shows a refusal but no correction (for example,
the refused and kept totals are equal), stop and report it under QUESTIONS rather than changing the scenario.

## Reviewer reruns (not for Codex)

- Mutation: drop the `report_selling_corrections` call from `after_identity()` and confirm the create test fails.

## Environment

- Network: yes (Docker socket for wp-env)
- Writable outside the worktree: `~/.wp-env`
- wp-env running for this worktree, composer deps installed; do not start, stop or destroy it.

## Output expected

End with the report format from ~/.codex/AGENTS.md (STATUS / CHANGED / ACCEPTANCE / NOT DONE / QUESTIONS /
NOTES / BEHAVIOUR CHANGES).
