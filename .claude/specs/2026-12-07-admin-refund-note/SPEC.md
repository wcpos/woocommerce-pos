# Codex job spec — pos_card / pos_cash: order note on a non-POS gateway refund

## Goal

When WooCommerce calls `process_refund()` on the WCPOS Card (`pos_card`) or Cash (`pos_cash`) gateway
outside a WCPOS request (in practice the WP Admin "Refund £X via Card/Cash" button), the gateway writes
exactly one order note saying the refund was recorded only, nothing was sent to a payment provider, and the
money must be returned to the customer outside WCPOS. It still returns `true` and changes nothing else.
Inside a WCPOS request (the POS app; Pro writes its own notes) it writes no note.

## Stakes

WP Admin refund of a manual gateway. No money moves in either path; the only change is an order note.
A failure costs a missing or extra note. Admin refunds must never be blocked, refused or altered: the
method must return `true` in every case, including when the order cannot be loaded.

## In scope (the only files you may edit)

- `includes/Payments/Abstract_POS_Gateway.php`
- `includes/Gateways/Card.php`
- `includes/Gateways/Cash.php`
- `tests/includes/Gateways/Test_Card_Gateway.php`
- `tests/includes/Gateways/Test_Cash_Gateway.php`

## Out of scope (do not edit)

- `includes/wcpos-functions.php` (use `wcpos_request()` as it is)
- `includes/Payments/Contract/*`, `includes/Services/*`, `includes/Gateways.php`
- `CHANGELOG.md`, `readme.txt`, `languages/*`, lockfiles, CI config, docs

## Context

- `includes/Gateways/Card.php:117-130` and `includes/Gateways/Cash.php:173-186`: both `process_refund( $order_id, $amount = null, $reason = '' )` only `return true;`.
- Both classes extend `WCPOS\WooCommercePOS\Payments\Abstract_POS_Gateway` (`includes/Payments/Abstract_POS_Gateway.php`), which already holds shared protected helpers (`pay_page_currency_position()` at line 37).
- `wcpos_request()` (`includes/wcpos-functions.php:159`, global function) returns true for a WCPOS request: `?wcpos=1` query var, an `X-WCPOS` header (read from `$_SERVER['HTTP_X_WCPOS']` in tests, see `tests/includes/Test_Gateways.php:520`), or a `/wcpos/vN/` REST route. Pro's till refund runs on a `/wcpos/v1/` route with that header, so it is a WCPOS request.
- WooCommerce passes `$amount` as a number or numeric string; it can be null (default argument).
- Existing tests `test_process_refund_returns_true` in both test files call `process_refund()` on an `OrderHelper::create_order()` order; they must keep passing unchanged.

## Interfaces and constraints

1. Add to `Abstract_POS_Gateway` one protected method:
   `protected function add_recorded_refund_note( $order_id, $amount ): void`
   - If `wcpos_request()` is true, return without doing anything.
   - Load the order with `wc_get_order( $order_id )`; if it is not a `WC_Order`, return.
   - Build the note (translatable, text domain `woocommerce-pos`, with a `/* translators: */` comment on each string):
     - when `$amount` is numeric: `sprintf( __( 'Refund of %s recorded only. Nothing was sent to a payment provider: return the money to the customer outside WCPOS.', 'woocommerce-pos' ), wc_price( $amount, array( 'currency' => $order->get_currency() ) ) )`
     - otherwise: `__( 'Refund recorded only. Nothing was sent to a payment provider: return the money to the customer outside WCPOS.', 'woocommerce-pos' )`
   - Add it with `$order->add_order_note( $note, 0, true )` (private note, attributed to the current user).
2. In `Card::process_refund()` and `Cash::process_refund()`: call `$this->add_recorded_refund_note( $order_id, $amount );` then `return true;`. Update each docblock's one-line summary to say it records the refund and notes that no money was sent. Signatures unchanged.

## Do not

- Return anything but `true`, throw, or add a `WP_Error` path
- Read `$_REQUEST`, `$_POST` or `$_GET`, or detect the admin screen in any other way than `! wcpos_request()`
- Add a hook, filter, option, setting, capability or meta key
- Change `supports`, capability flags, or any other method
- Touch the order status, totals, stock or the refund object
- Refactor or reformat code outside the change
- Create plan, notes or scratch files; commit or push

## Pre-authorised actions

- Edit the in-scope files
- Run the acceptance commands below (wp-env is already running; do not start, stop or destroy it)

## Budget

- Max non-test lines changed: 45
- Max total lines changed: 200

If you are about to exceed either, STOP and report why instead of continuing.
Splitting the work across more files does not raise the budget.
The budget is a stop rule, not a target. Never strip tests, comments or formatting to fit.
Run every acceptance command in the foreground and wait for its exit code.

## Tests to add (in each of `Test_Card_Gateway.php` and `Test_Cash_Gateway.php`)

Count notes with `wc_get_order_notes( array( 'order_id' => $order->get_id() ) )` before and after, so notes
the order helper already wrote do not matter. Save and restore `$_SERVER` in `try/finally` when a test sets
`$_SERVER['HTTP_X_WCPOS']`; make sure the admin tests run with `HTTP_X_WCPOS` unset.

- `test_process_refund_outside_pos_adds_one_recorded_only_note`: amount `10.00`; returns true; exactly one new note; its content contains `recorded only`, `outside WCPOS`, and the formatted amount (`wp_strip_all_tags( wc_price( 10.00 ) )` found in `wp_strip_all_tags( $note->content )`).
- `test_process_refund_outside_pos_without_amount_adds_note_without_amount`: `process_refund( $id )`; returns true; exactly one new note, content contains `Refund recorded only`.
- `test_process_refund_in_pos_request_adds_no_note`: `$_SERVER['HTTP_X_WCPOS'] = '1'`; returns true; zero new notes.
- `test_process_refund_unknown_order_returns_true`: `process_refund( 999999, 5 )` returns true and does not error.
- `test_wc_create_refund_via_gateway_adds_one_note` (end to end): create an order, `$order->set_payment_method( '<pos_card|pos_cash>' )`, total at least 10, save; make the gateway available to WooCommerce by setting `WC()->payment_gateways()->payment_gateways` to include `$this->gateway` keyed by its id (save and restore the original array in `try/finally`); call `wc_create_refund( array( 'order_id' => $id, 'amount' => 5, 'refund_payment' => true ) )`; assert the result is a `WC_Order_Refund` (not `WP_Error`) and exactly one new note contains `recorded only`.

## Acceptance criteria (runnable)

```sh
/Users/claude/.claude/jobs/6aeb525c/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Gateways/Test_Card_Gateway.php
/Users/claude/.claude/jobs/6aeb525c/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Gateways/Test_Cash_Gateway.php
/Users/claude/.claude/jobs/6aeb525c/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' cli -- vendor/bin/phpcs includes/Payments/Abstract_POS_Gateway.php includes/Gateways/Card.php includes/Gateways/Cash.php
```

## Reviewer reruns (not for Codex)

```sh
# full Gateways + Payments directories on the CI WooCommerce version
vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Gateways --test-suffix .php
```

## Environment

- Network: yes, to reach the local wp-env containers (Docker)
- Writable outside the worktree: `~/.wp-env/wp-env-admin-refund-note-885ecc24`
- wp-env is running for this worktree (WooCommerce 11.3.1, composer vendor installed); do not start or stop it

## Output expected

End with the report format from ~/.codex/AGENTS.md (STATUS / CHANGED / ACCEPTANCE / NOT DONE / QUESTIONS /
NOTES / BEHAVIOUR CHANGES). If the spec is ambiguous or wrong, stop and put the question under QUESTIONS.
