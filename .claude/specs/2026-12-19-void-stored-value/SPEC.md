# Codex job spec — a till void of a sale holding stored value needs Refund

## Goal

On a v2 till push, `Sale_Action_Guard` must treat a sale that carries a stored-value tender (a Pro gift
card or store credit) as holding money. A cancel or delete of such a sale then needs the Refund
capability as well as Void, and an itemless sale carrying stored value is no longer an "empty cart" that
needs no capability. Today Pro gives the balance back on the order's cancel/delete events, so a till
user without Refund can return stored value.

## Stakes

Money and permissions on every till push. A wrong answer either lets a cashier without Refund return a
gift-card balance (the bug) or refuses ordinary voids. WP Admin is not affected: the guard is called only
by `includes/API/V2/Writers/Order_Writer.php` on v2 pushes; do not touch any other caller.

Combination table (tests already committed in
`tests/includes/Sync/Test_Rest_Dispatch_Sale_Actions.php`; do not edit that file):

| Case | Expected | Test |
|---|---|---|
| Open sale, 1 item, stored-value line 10.00, cancel, Void yes / Refund no | 403 `wcpos_refund_not_permitted` | `test_void_cancel_open_sale_with_stored_value_without_refund_capability_returns_403` |
| Same, delete push | 403 `wcpos_refund_not_permitted`, not trashed | `test_void_delete_open_sale_with_stored_value_without_refund_capability_returns_403` |
| Itemless open sale, stored-value line 5.00, delete, Void no | 403 `wcpos_void_not_permitted` (not an empty cart) | `test_void_delete_itemless_sale_with_stored_value_without_capability_returns_403` |
| Stored-value line 10.00, Void and Refund | 200, cancelled | `test_void_cancel_open_sale_with_stored_value_with_both_capabilities_cancels` |
| Only zero-amount lines (`'0.00'`, `'0'`), Void yes / Refund no | 200, cancelled | `test_void_cancel_with_only_zero_stored_value_lines_with_void_without_refund_cancels` |
| The line belongs to another order | 200, cancelled | `test_void_cancel_when_another_order_holds_stored_value_with_void_without_refund_cancels` |
| No `stored_value` field registered (Pro absent) | unchanged behaviour | every pre-existing test in the same file |
| Ledger row and stored value together | already refused by `holds_money()`; unchanged | existing split-sale tests in the same file |

## In scope (the only files you may edit)

- `includes/Services/Sale_Action_Guard.php`

## Out of scope (do not edit)

- `includes/Payments/Contract/Sale_State.php` (its `has_money()` feeds `Selling_Guard` and the currency check; leave it alone)
- `includes/API/V2/Writers/Order_Writer.php`
- `tests/includes/Sync/Test_Rest_Dispatch_Sale_Actions.php` and every other test file
- `CHANGELOG`, `readme.txt`, docs, CI config, lockfiles

## Context

- Pro registers a read-only REST field on object type `shop_order`, field name `stored_value`, with
  `register_rest_field()`. WordPress keeps registered fields in the global
  `$GLOBALS['wp_rest_additional_fields']['shop_order']['stored_value']`, an array whose `get_callback`
  is a callable. WordPress itself calls it as
  `call_user_func( $get_callback, $prepared_array, $field_name, $request, $object_type )`; Pro's callback
  reads only `$prepared_array['id']` (the order id) and returns a list of lines, each an array with string
  keys `extension`, `kind`, `line_id`, `code`, `display`, `amount` (a decimal string such as `'10.00'`),
  `order_shape`. Without Pro the field is not registered.
- `includes/Services/Sale_Action_Guard.php` on this branch: `void_refusal()` (about line 118) asks for
  Refund when `$state->holds_money()`; `is_empty_cart()` (about line 139) returns false when the stored
  order has money (`$state->has_money()`) or sale items.
- Tests: `tests/includes/Sync/Test_Rest_Dispatch_Sale_Actions.php` registers a stand-in field in
  `stored_value_lines()` and unsets it in `tearDown()`.

## Interfaces and constraints

1. Add one private static method to `Sale_Action_Guard`:

   ```php
   private static function holds_stored_value( \WC_Order $order ): bool
   ```

   - Read `$GLOBALS['wp_rest_additional_fields']['shop_order']['stored_value']['get_callback'] ?? null`.
     When it is not callable, return false.
   - Call it with `array( 'id' => $order->get_id() )`, `'stored_value'`, `new \WP_REST_Request()`,
     `'shop_order'` (WordPress's own argument order).
   - Return true when the result is an array holding at least one array line whose `amount` is numeric
     (`is_numeric()`) and not zero (`0.0 !== (float) $line['amount']`). Anything else is false.
   - Do not catch exceptions: a callback that throws fails the push (fail closed).
   - Docblock: what it reads (Pro's read-only `stored_value` REST field on `shop_order`: gift card and
     store credit lines from each plugin's own records), that a non-zero line is money a void gives back,
     and that it is false when no plugin registers the field.
2. `void_refusal()`: the Refund check runs when
   `$stored && $state && ( $state->holds_money() || self::holds_stored_value( $stored ) )`.
   `holds_money()` stays first so the callback runs only when the ledger says no money.
   Update its docblock sentence to say a stored-value line counts as money held.
3. `is_empty_cart()`: inside `if ( $stored )`, the stored sale is not an empty cart when it also
   `self::holds_stored_value( $stored )`; put that call last in the existing `||` chain. Update the
   docblock ("no money" includes no stored value).
4. Class docblock: extend the last paragraph so it says a void of a sale that holds money, or stored
   value, gives money back, so it needs Refund too.
5. `judge_delete()` docblock: add one line: a delete WooCommerce itself refuses answers its raw
   `woocommerce_rest_cannot_delete`, which the app's void (monorepo
   `packages/query/src/mutations/void-order.ts`, `isCannotDelete`) turns into a cancel push, so a
   delete is never refused here with a `*_not_permitted` code for a missing delete capability.
6. Keep every public signature unchanged. WordPress coding standards (tabs, `array()`, Yoda conditions).

## Do not

- Add a filter, action, capability, option, setting, table, meta key or constant
- Change `Sale_State` or any caller of the guard
- Cache or memoise the callback result
- Add locking, retries, fallbacks or try/catch
- Refactor or reformat code outside the change
- Edit any test or create a test
- Create plan, notes or scratch files
- Commit or push

## Pre-authorised actions

- Edit `includes/Services/Sale_Action_Guard.php`
- Run the acceptance commands below

## Budget

- Max non-test lines changed: 45
- Max total lines changed: 45

If you are about to exceed either, STOP and report why instead of continuing.
Splitting the work across more files does not raise the budget.
The budget is a stop rule, not a target: if the work is about to exceed it,
stop and report the overrun and its reason under NOT DONE. Never strip
tests, comments or formatting to fit.
Run every acceptance command in the foreground and wait for its exit code.
The launcher (`codex-job.sh`) grants the machine's test slot per command:
Codex wraps each suite in `test-slot-run`, which the launcher puts on its PATH.

## Acceptance criteria (runnable)

wp-env is already running for this worktree. Write the binary path out literally.

```sh
test-slot-run --wait 600 /Users/claude/.claude/jobs/cea460a3/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Sync/Test_Rest_Dispatch_Sale_Actions.php
/Users/claude/.claude/jobs/cea460a3/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpcs includes/Services/Sale_Action_Guard.php
```

The first must show 51 tests, all passing (before the change, the three `..._returns_403` stored-value
tests fail with "200 is identical to 403"). The second must report no errors. If a test fails for a
reason this spec does not explain, stop and report it under QUESTIONS rather than changing a test.

## Reviewer reruns (not for Codex)

- Mutations: drop the `holds_stored_value()` call from `void_refusal()`; from `is_empty_cart()`; make the
  zero check `true`; drop the id argument. Each must fail a named test.
- Full PHP suite and the Pro suite against this free branch.

## Environment

- Network: yes (Docker socket for wp-env)
- Writable outside the worktree: `~/.wp-env`
- wp-env running for this worktree, composer deps installed; do not start, stop or destroy it.

## Output expected

End with the report format from ~/.codex/AGENTS.md (STATUS / CHANGED /
ACCEPTANCE / NOT DONE / QUESTIONS / NOTES / BEHAVIOUR CHANGES). If the spec is
ambiguous or wrong, stop and put the question under QUESTIONS. Do not guess.
A remark that did not stop the work goes under NOTES and STATUS stays done.
