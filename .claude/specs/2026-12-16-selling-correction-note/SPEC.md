# Codex job spec: note a price the selling guard corrects on an open sale

## Goal

When a v2 push UPDATE asks for a line price the cashier is not permitted to give (a lower price without
`apply_woocommerce_pos_discounts`, a higher or changed price without `edit_woocommerce_pos_prices`) on a sale
that carries no payment, the selling guard puts the store's price back on that line. That works, but the store
keeps no trace of it: the refusal goes only into the push's ack. A till working offline with stale permissions
then records the cash it took at its own price, and the sale is left part-paid with nothing on the order to
explain the balance (soak21 order 5578).

After this job, the push that makes the correction also writes one customer-hidden order note and one log
line, naming the cashier, the item, the price refused and the price kept. Nothing about amounts or status
changes. A repeat push of the same edit adds nothing.

## Stakes

The note sits on the sync write path of every POS order update. A fatal error or a thrown exception there
fails the push. A wrong note is only cosmetic, but a duplicate note on every resync would flood the order
history. The note writes no money and changes no totals or statuses. Money combination table (the job
touches no totals; each row says why):

| Case | Covered by |
|---|---|
| Open sale, refused lower price, then a till cash record at the refused price (the 5578 flow) | test 6 |
| Open sale, the same edit pushed twice | test 2 |
| Open sale, two different refused prices on the same line in turn | test 3 |
| Edit made with the permission (no refusal) | test 4 |
| Sale already carrying a payment: refusal kept and noted by the existing path | test 5, plus the existing `test_selling_price_change_on_a_sale_carrying_a_payment_is_kept_and_reported` |
| Refused price raise (`edit_woocommerce_pos_prices`) | test 1b |
| Create (POST) with a refused price | not covered, on purpose: a create cannot carry a payment, and the create ack returns the corrected document before any tender can be taken (a tender needs the order id) |
| Refused coupon, quick discount, custom line or tax change dropped on an open sale | not covered: out of the ruled scope (price corrections only). Tracked by the v2.1.1 follow-up issue |

## In scope (the only files you may edit)

- `includes/Services/Selling_Guard.php`
- `includes/API/V2/Writers/Order_Writer.php`
- `includes/Services/Order_Notes.php`
- `tests/includes/Sync/Test_Rest_Dispatch_Selling_Permissions.php`

## Out of scope (do not edit)

- `includes/API/V2/Write_Controller.php`: the ack is built from `selling_refused` and must not change
- `includes/Services/Pos_Order_Audit.php`, `includes/Sync/Order_Serializer.php`: no new meta, no revision change
- `includes/API/V2/Payments_Controller.php` and everything under `includes/Payments/`: the record path does not change
- `tests/includes/Services/Test_Selling_Guard*.php`: they call `judge()` and `judge_prices()` directly and must still pass unchanged
- Lockfiles, CI config, docs, readme.txt, the changelog, `languages/`

## Context

- `Selling_Guard::judge()` (`includes/Services/Selling_Guard.php:69-89`) runs the judges in turn: taxes, then
  coupons, prices and custom lines. It merges each judge's `refused` entries and returns
  `array( 'forward' => …, 'refused' => … )`.
- `Selling_Guard::judge_prices()` (`:101-131`) loops over the pushed `line_items`. For each line it sets
  `$missing`, the permissions the line needs and the current user lacks. When `$missing && ! $paid` it
  replaces the line with `self::restore_line( $line, $view, $ref, array() )`. That restored line always has a
  string `total`: the store's line total before tax. The loop has `$view['item']` (the stored
  `WC_Order_Item_Product`, or null for a new line) and `self::product( $view )` (`:913`, a `?WC_Product`),
  and the quantity helper `self::qty( $value ): string` (`:694`). The pushed `$line` carries `total` and
  `subtotal` as decimal strings when the till sends money (it always does for product lines).
- `Order_Writer::prepare_order_update_after_read()` calls `Selling_Guard::judge( … )` at
  `includes/API/V2/Writers/Order_Writer.php:708`. It puts `'selling_refused' => $judged['refused']` into the
  returned `context` (`:792`).
- `Order_Writer::after_update()` (`:320-343`) receives that `context`. It ends by calling
  `$this->report_kept_selling_changes( $id, $context['selling_refused'] ?? array() )` (`:342`, defined at
  `:353`). That method notes refusals that were *kept* on a paid sale; it does not see dropped ones and must
  not change.
- `Order_Notes` (`includes/Services/Order_Notes.php`) adds notes with `$order->add_order_note( $note, 0, true )`
  (customer-hidden, added by user). It also has `Order_Notes::cashier_name( $user_id )`. The amount formatting
  pattern with the order's currency is `add_cash_note()` at `:173-183`.
- `Logger::warning( string $message, array $context )` is already imported and used in `Order_Writer`.
- Test helpers in `tests/includes/Sync/Test_Rest_Dispatch_Selling_Permissions.php`:
  - `make_pos_order( $status, $qty, $price = '10', $regular = '10' )` (`:222`) returns an order id
  - `first_item( $order_id )`, plus `pos_line( $item_id, $price, $regular, $qty )` (`:241`), which builds a
    pushed line with `subtotal`/`total` = price × qty
  - `push_update( $order_id, $payload )` (`:258`) pushes with the current revision
  - `deny( $cap )`, plus the constants `self::PRICES` and `self::DISCOUNTS`
  - `capture_log( array &$logged )` (`:302`), removed with `remove_filter( 'wcpos_logging', $capture, 10 )`
  - `notes_starting( $order_id, $prefix )` (`:354`)
  - `record_cash( $order_id, $amount )`, from the trait `tests/Helpers/Money_Route_Envelope.php`
- The pinned test `test_selling_offline_edge_cash_for_the_stripped_discount_leaves_a_balance` (`:634`) and
  `test_selling_price_raise_open_sale_without_permission_restores_the_line` (`:651`) must keep passing
  unchanged. The second one asserts that no captured log message contains the string `not_permitted`, so the
  new log line must not contain that string (it contains "not permitted" with a space; that is fine).

## Interfaces and constraints

1. **`Selling_Guard::judge_prices()`**: start with `$corrections = array();`. In the existing
   `if ( $missing && ! $paid )` branch, after the line is restored, append one entry when the pushed line
   carries a numeric `total`, or else a numeric `subtotal`. With neither, append nothing.
   ```php
   array(
       'item'        => <$view['item'] ? $view['item']->get_name() : ( self::product( $view ) ? self::product( $view )->get_name() : '' )>,
       'quantity'    => self::qty( $line['quantity'] ?? $view['qty'] ),
       'permissions' => array_values( $missing ),          // capability strings, as refused
       'refused'     => (string) <pushed total, else pushed subtotal>,
       'kept'        => (string) $forward['line_items'][ $i ]['total'],   // the restored line's total
   )
   ```
   Return `self::result( $forward, $refused, $paid ) + array( 'corrections' => $corrections )`. Do not
   change `result()`, its signature or the `refused` entries.
2. **`Selling_Guard::judge()`**: collect the corrections. Initialise `$corrections = array();` next to
   `$entries`. In the loop, next to the `$entries = …` line, add
   `$corrections = array_merge( $corrections, $judged['corrections'] ?? array() );`. Add
   `'corrections' => $corrections` to the returned array. Update the `@return` docblocks of both methods to
   add `corrections: list<array{item: string, quantity: string, permissions: list<string>, refused: string, kept: string}>`.
   The `WP_Error` returns are unchanged.
3. **`Order_Writer`**:
   - At `:792`, add `'selling_corrections' => $judged['corrections'] ?? array(),` beside `'selling_refused'`.
     The create path (`:93`, `:111`) does not change.
   - In `after_update()`, right after the `report_kept_selling_changes()` call, call a new
     `private function report_selling_corrections( int $id, array $corrections ): void`. It returns at once
     when `$corrections` is empty. Otherwise it loads `wc_get_order( $id )` (and returns if that is not a
     `\WC_Order`), then for each entry calls
     `Order_Notes::add_selling_correction_note( $order, $entry, get_current_user_id() )`. When that returns
     a string (the note was added), it logs
     `Logger::warning( sprintf( 'WCPOS order #%d: %s', $id, $text ), array( 'order_id' => $id ) )`.
4. **`Order_Notes::add_selling_correction_note( WC_Order $order, array $correction, int $user_id ): ?string`**
   builds the note text, writes it unless the order already has it, and returns the text it wrote, or null
   when it wrote nothing.
   - Text (translatable, one string, with translators comment):
     `__( '%1$s rang %2$s × %3$s at %4$s; not permitted (%5$s); kept the store price %6$s.', 'woocommerce-pos' )`
     with: 1 = `self::cashier_name( $user_id )`, 2 = `$correction['quantity']`, 3 = `$correction['item']`,
     4 = money( `refused` ), 5 = the permission words, 6 = money( `kept` ).
   - money( x ) = `html_entity_decode( wp_strip_all_tags( wc_price( x, array( 'currency' => $order->get_currency() ) ) ), ENT_QUOTES, 'UTF-8' )`.
     That gives plain text such as `$11.00`.
   - Permission words: each capability in `$correction['permissions']`, in the given order, maps to
     `Selling_Guard::DISCOUNTS` → `__( 'discounts', 'woocommerce-pos' )` and `Selling_Guard::PRICES` →
     `__( 'price changes', 'woocommerce-pos' )`. Any other value is used as is. Join with `', '`.
   - Dedupe: before adding, read
     `wc_get_order_notes( array( 'order_id' => $order->get_id(), 'type' => 'internal' ) )`. If any note's
     `html_entity_decode( wp_strip_all_tags( $note->content ), ENT_QUOTES, 'UTF-8' )` equals the text, return
     null without adding.
   - Otherwise add it with `$order->add_order_note( $text, 0, true )` and return `$text`.
   - Example of a finished note: `Jo Cashier rang 1 × Widget at $11.00; not permitted (discounts); kept the store price $12.00.`
5. PHP 7.4 compatible syntax. Use tabs and the WordPress coding style of the surrounding code.

## Tests (append to `tests/includes/Sync/Test_Rest_Dispatch_Selling_Permissions.php`, Arrange / Act / Assert, `assertSame( expected, actual )`)

Write a private helper in the test class, `correction_note( string $cashier, string $qty, string $item, string $refused, string $kept, string $words ): string`.
It returns the exact expected text, built with `sprintf` from the same English format as in point 4 above.
Use `wp_get_current_user()->display_name` for the cashier, the product name from
`$this->first_item( $order_id )->get_name()` for the item, and `'$11.00'`-style amounts (the test store
currency is USD, two decimals). Count notes with `notes_starting( $order_id, $expected_text )`.

1. `test_selling_price_correction_on_open_sale_writes_one_note_and_one_log_line`:
   `make_pos_order( 'pos-open', 1, '12', '12' )`, `deny( self::DISCOUNTS )`, capture the log, push
   `pos_line( $item, '11', '12', 1 )`. Expect: 200, the subtotal stays `12.00`, exactly 1 note with text
   `… rang 1 × <name> at $11.00; not permitted (discounts); kept the store price $12.00.`, and exactly 1
   captured log message starting `sprintf( 'WCPOS order #%d: ', $order_id ) . <that text>`. The note is
   not a customer note (`$note->customer_note` is false).
   1b. `test_selling_price_raise_correction_on_open_sale_names_price_changes`:
   `make_pos_order( 'pos-open', 2 )`, `deny( self::PRICES )`, push `pos_line( $item, '12', '10', 2 )`.
   Expect exactly 1 note `… rang 2 × <name> at $24.00; not permitted (price changes); kept the store price $20.00.`
2. `test_selling_price_correction_repeat_push_adds_no_second_note`: as test 1, then push the same line again
   (a second `push_update` with the same payload). Expect both pushes 200, 1 note, and on the second push
   no new captured log message starting `WCPOS order #<id>: ` that contains `rang`.
3. `test_selling_price_correction_different_refused_price_adds_one_more_note`: as test 1, then push
   `pos_line( $item, '10', '12', 1 )`. Expect 2 notes in total: one for `$11.00`, one for `$10.00`.
4. `test_selling_price_edit_with_permission_writes_no_correction_note`: no `deny`; push
   `pos_line( $item, '11', '12', 1 )`. Expect 200, the subtotal `11.00`, and 0 notes containing ` rang `
   (filter `wc_get_order_notes` yourself).
5. `test_selling_price_change_on_paid_sale_adds_no_correction_note`: copy the arrange of
   `test_selling_price_change_on_a_sale_carrying_a_payment_is_kept_and_reported` (`:825`). Expect 1
   `Kept without permission` note, as today, and 0 notes containing ` rang `.
6. `test_selling_offline_record_after_price_correction_leaves_balance_explained`: the 5578 flow.
   `make_pos_order( 'pos-open', 1, '12', '12' )`, `deny( self::DISCOUNTS )`, push
   `pos_line( $item, '11', '12', 1 )`, then `record_cash( $order_id, '11.00' )`. Expect: record 200, total
   `12.00`, status `pos-partial` (unchanged behaviour), exactly 1 correction note. The record adds no further
   note containing ` rang `.

Do not modify any existing test.

## Do not

- Add order meta, options, transients, tables or columns; add anything to `Pos_Order_Audit` or `Order_Serializer`
- Change any amount, total, status, the ack shape, `refused` entries or the record/payments path
- Write the note from `judge_prices()` or anywhere inside the guard; the guard only reports, `Order_Writer` writes
- Save the order inside a WooCommerce save hook (`add_order_note` from `after_update` is outside save hooks, as `report_kept_selling_changes` already does)
- Add locking, retries, caching, feature flags or new hooks/filters
- Refactor or reformat code outside the change
- Create plan, notes or scratch files
- Commit or push
- Read a GitHub issue, PR or comment raw

## Pre-authorised actions

- Edit the in-scope files listed above
- Run the acceptance commands below (they use the already running wp-env through Docker)

## Budget

- Max non-test lines changed: 80
- Max total lines changed: 330

If you are about to exceed either, STOP and report why instead of continuing.
Splitting the work across more files does not raise the budget.
The budget is a stop rule, not a target: if the work is about to exceed it,
stop and report the overrun and its reason under NOT DONE. Never strip
tests, comments or formatting to fit.
Run every acceptance command in the foreground and wait for its exit code;
never start one in the background and wait to be woken.
The launcher (`codex-job.sh`) grants the machine's test slot per command.

## Acceptance criteria (runnable)

wp-env is already running for this worktree (WooCommerce 11.3.2, composer deps installed in tests-cli).
Write the wp-env binary path out literally in each command.

```sh
test-slot-run --wait 600 /Users/claude/.claude/jobs/0ee1b0b5/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Sync/Test_Rest_Dispatch_Selling_Permissions.php --filter 'correction'
test-slot-run --wait 600 /Users/claude/.claude/jobs/0ee1b0b5/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Sync/Test_Rest_Dispatch_Selling_Permissions.php
test-slot-run --wait 600 /Users/claude/.claude/jobs/0ee1b0b5/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Services --test-suffix .php --filter 'Selling_Guard|Order_Notes'
/Users/claude/.claude/jobs/0ee1b0b5/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpcs includes/Services/Selling_Guard.php includes/API/V2/Writers/Order_Writer.php includes/Services/Order_Notes.php
```

The first must show 7 tests (1, 1b, 2, 3, 4, 5, 6), all passing; adjust no other test to make it so. The
third's `Tests:` count must be non-zero, with no failures. phpcs must report no errors in the changed
lines (pre-existing warnings elsewhere in these files are not yours).

## Reviewer reruns (not for Codex)

- The pinned and paid tests by name: `--filter 'offline_edge|price_change_on_a_sale_carrying|price_raise_open_sale'`.
- `tests/includes/Sync/Test_Write_Controller.php` and `tests/includes/Sync/Test_Rest_Dispatch_Money_Model.php` (both count order notes).
- phpstan on the three production files (`--debug`).
- Mutation checks: (a) drop the dedupe check → test 2 fails; (b) do not collect corrections in `judge()` → tests 1, 1b fail; (c) write the note also when `$paid` → test 5 fails.
- CI's full PHP matrix on the PR head.

## Environment

- Network: yes (Docker socket for wp-env)
- Writable outside the worktree: `~/.wp-env` (wp-env run may write its cache)
- wp-env running for this worktree, composer deps installed; do not start, stop or destroy it.

## Output expected

End with the report format from ~/.codex/AGENTS.md (STATUS / CHANGED / ACCEPTANCE / NOT DONE / QUESTIONS /
NOTES / BEHAVIOUR CHANGES). If the spec is ambiguous or wrong, stop and put the question under QUESTIONS. Do
not guess. A remark that did not stop the work goes under NOTES and STATUS stays done.
