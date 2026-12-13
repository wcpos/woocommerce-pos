# Codex job spec — Selling_Guard sees a rebound the way WooCommerce does (free#3029: RB1, RB2, VR1)

## Third pass: read this first (round-2 re-derive nit on 6e8c31e70)

Passes one and two are committed, and the round-2 re-derive approved them. This pass is **test-only** and changes one test. Do not edit `includes/` or any other test.

Test 11, `test_rebind_stored_product_line_carrying_product_id_zero_and_a_variation_id_is_not_rebound`, cannot fail. V is priced the same as A (10), so a guard that wrongly binds V judges the same money and refuses nothing. Change it so that it pins the binding:

- After `$variation = $this->variation();`, set the variation's regular price and price to `'7'` and save it, before the line is built.
- Push its honest money: `g1_line( $variation, '7', 3, '21.00', null, array( 'product_id' => 0, 'variation_id' => $variation->get_id() ) )`.
- Keep DISCOUNTS and PRICES denied.
- Keep the existing assertions: status 200; one item, still product A with variation 0; quantity 3; money `array( '30.00', '30.00' )`.
- Add `assertContains( $this->refusal( Selling_Guard::DISCOUNTS ), $response->get_data()['refused'] ?? array() )`.

The re-derive's probe Q shows this push is refused DISCOUNTS and PRICES with A kept at 30 on the head, while at `284dd30f7` A is saved at 21.00 with refused=[].

Budget for this pass: at most 20 test lines changed and 0 non-test lines. The acceptance commands below are unchanged; the `rebind` filter still runs 11 tests per store.

## Second pass: read this first (independent re-derive of 284dd30f7)

The first pass is committed. It fixed RB1, RB2 and VR1, and its 7 `rebind` tests stay unchanged. The re-derive found that `bound_product()` mirrors wc/v3's `get_product_id()` only partly, on the **forwarded** line the guard judges. The guard runs after `Order_Write_Payload` has shaped that line (`Order_Writer::prepare_order_update_after_read()` L695-708). Three pushes that base refuses are now saved with `refused=[]`. This pass closes them and changes nothing else.

Read `~/agent/handoff/pos-3054-rederive/VERDICT.md` (Q1 table and findings 1–3) and the probe arrangements in `~/agent/handoff/pos-3054-rederive/probes.diff`.

### What wc/v3 11.3.2 does (`class-wc-rest-orders-v2-controller.php` L881-893, under `~/.wp-env`)

- `get_product_id()` checks, in order:
  1. a non-empty `sku` → `wc_get_product_id_by_sku()`;
  2. else `product_id` when `variation_id` is empty;
  3. else `variation_id`.
- It works on values the schema has already sanitized: `product_id` and `variation_id` are integers, so `"0.0"`, `"00"`, `"-0"` and `" 0"` are all 0.
- On WooCommerce < 11.4, `Order_Write_Payload::normalize_line_item_product_identity()` (L720-722) gives every `product_id: 0` line a **sentinel `sku`** that resolves to nothing. That line keeps its `variation_id`. wc/v3 ranks the sku first, binds nothing, and the line stays custom:
  - a stored line is left unchanged;
  - a create makes a custom line.

### Change: `Selling_Guard::bound_product()` only

1. Read each id the way the schema does: `is_numeric( $v ) ? (int) $v : 0` for `product_id` and `variation_id`. Then apply the empty/zero tests to those ints, not to the raw values.
2. Before the id tests: when `$line['sku']` is a non-empty string, bind `wc_get_product_id_by_sku( $line['sku'] )` and nothing else. If that id is 0 or does not resolve, return null. Do not fall through to the ids.
3. Update the docblock: name the sku-first rule and the sentinel, and drop the sentence that says the guard ignores sku.

Effect through the existing `line_view()`, with no edit to it:
- A sentinel-sku line with a stored item keeps the stored item. A stored misc line stays custom; a stored product line stays its product.
- A sentinel-sku create falls to the pushed-ids branch with `pid` 0, so `judge_custom_lines` sees a custom line.

If a test below still fails after these three changes, you may edit `line_view()`'s final `else` branch only. Name why under BEHAVIOUR CHANGES.

### Four more tests (append after the existing `rebind` tests)

Each name contains `rebind`. Build each from the matching probe in `probes.diff`: same helpers, with real assertions instead of `probe_dump`.

8. `test_rebind_string_zero_variation_id_is_judged_as_the_product_id` (probe B):
   - Use a data provider or a loop over `'0.0'`, `'00'`, `'-0'`, `' 0'`.
   - Stored A 10×3; push `{id, product_id: B (25), variation_id: <string>, quantity 3, 30.00}` with DISCOUNTS and PRICES denied.
   - Expect refused to include PRICES.
   - Expect the line put back at B × 3 = 75.00 (subtotal and total), as the int-0 control does.
9. `test_rebind_new_custom_line_carrying_a_variation_id_is_refused_custom_lines` (probe A):
   - CUSTOM_LINES denied; create `{product_id: 0, variation_id: V, name: 'Gift', V's price}`.
   - Expect refused to include CUSTOM_LINES and no line item saved.
10. `test_rebind_stored_custom_line_carrying_a_variation_id_keeps_its_money` (probe D):
    - Stored misc "Gift" 50×1; push `{id, product_id: 0, variation_id: V, V's price}` with CUSTOM_LINES, DISCOUNTS and PRICES denied.
    - Expect refused to include CUSTOM_LINES.
    - Expect the item to stay `product_id` 0 at 50.00 subtotal and total.
11. `test_rebind_stored_product_line_carrying_product_id_zero_and_a_variation_id_is_not_rebound`:
    - Stored A 10×3; push `{id, product_id: 0, variation_id: V, quantity 3, V's price × 3}` with DISCOUNTS and PRICES denied.
    - Expect the saved item to be A (`product_id` A, `variation_id` 0) at 30.00.
    - Do not assert the refused list.

Tests 8–10 must fail on the committed head (284dd30f7) and pass after. Test 11 documents the mirrored binding.

### Second-pass budget

- At most 25 non-test lines and 200 test lines added in this pass. The overall budget below still applies.
- The `rebind` filter now runs **11** tests per store (the acceptance count below changes from 7 to 11).
- The in-scope files, the "Do not" list and the acceptance commands are unchanged.

## Goal

**Second pass.** The first job's work is committed at HEAD (`wip(codex)` commit). Change only what this
revision asks for: remove the `sku` branch from `bound_product()` and its docblock wording, delete
`test_rebind_by_sku_is_judged_as_the_sku_product` and `test_new_line_named_by_sku_only_is_judged`, add test 6
below, then run every acceptance command. Leave the rest of the committed work as it is.


`Selling_Guard::line_view()` must decide which product a pushed line item ends up bound to exactly the way
WooCommerce's REST orders controller does, and a rebound stored line with `quantity` omitted must be judged
and put back at the stored quantity (WooCommerce keeps it). Today a cashier without the PRICES or DISCOUNTS
permission can save a rebound line at one unit's money, or at another product's price (issue free#3029,
rows RB1, RB2, VR1 of `.claude/specs/2026-12-08-625-a-price-line-tax-guards/KNOWN-LIMITS.md`).

## Stakes

Permission gate on line prices of a sale (money, High tier). A wrong verdict either lets a restricted cashier
change what a customer pays, or refuses an honest push. Combination rows, each with its test below:

| Case | Test |
|---|---|
| Rebound to another product, quantity omitted, one unit's money (cut) | `test_rebind_quantity_omitted_one_unit_money_is_refused_and_restored_at_stored_quantity` |
| Rebound, quantity omitted, honest stored-quantity money | `test_rebind_quantity_omitted_honest_money_is_kept_at_stored_quantity` |
| Return line (stored quantity negative) rebound, quantity omitted, sign flipped | `test_rebind_return_line_quantity_omitted_flipped_money_is_refused` |
| `variation_id` = the simple product's own id, quantity omitted (no rebind in WooCommerce) | `test_rebind_variation_id_naming_the_simple_product_is_not_a_rebound` |
| Stored variation line, new `product_id`, `variation_id` omitted | `test_rebind_variation_line_to_product_with_variation_id_omitted_is_judged_as_that_product` |
| Stored line pushed with a stale `sku` of another product (stripped before wc/v3, so no rebind) | `test_rebind_sku_on_a_product_line_does_not_rebind` |
| Permission granted (flag-on control) | `test_rebind_quantity_omitted_with_permissions_is_kept_as_pushed` |
| Paid sale | not covered here: the paid path (report, keep) is unchanged by this job and covered by the existing `*_on_a_paid_sale_*` tests |

## In scope (the only files you may edit)

- `includes/Services/Selling_Guard.php`
- `tests/includes/Services/Test_Selling_Guard_Codex_Findings.php`

`tests/includes/Services/Test_Selling_Guard_Codex_Findings_HPOS.php` extends the CPT class and reruns every
test in it under HPOS: do not edit it, it picks the new tests up by itself.

## Out of scope (do not edit)

- `includes/API/V2/Writers/Order_Writer.php`, `includes/API/V2/Write_Controller.php`
- `includes/Services/Selling/*.php`, `includes/Services/Decimal_Quantities.php`
- Every other test file, including `Test_Selling_Guard.php`, `Test_Selling_Guard_HPOS.php`,
  `Test_Selling_Guard_Two_Phase*.php`, `tests/includes/Sync/Test_Rest_Dispatch_Selling_Permissions.php`
- `.claude/specs/2026-12-08-625-a-price-line-tax-guards/KNOWN-LIMITS.md` (the reviewer updates it)
- CHANGELOG, readme, lockfiles, CI config, `.wp-env*.json`

## Context

WooCommerce 11.3 (`includes/rest-api/Controllers/Version2/class-wc-rest-orders-v2-controller.php`):

```php
protected function get_product_id( $posted, $action = 'create' ) {
	if ( ! empty( $posted['sku'] ) ) {
		$product_id = (int) wc_get_product_id_by_sku( $posted['sku'] );
	} elseif ( ! empty( $posted['product_id'] ) && empty( $posted['variation_id'] ) ) {
		$product_id = (int) $posted['product_id'];
	} elseif ( ! empty( $posted['variation_id'] ) ) {
		$product_id = (int) $posted['variation_id'];
	} elseif ( 'update' === $action ) {
		$product_id = 0;
	} else { throw ...; }
	return $product_id;
}

protected function prepare_line_items( $posted, $action = 'create', $item = null ) {
	$item    = is_null( $item ) ? new WC_Order_Item_Product( ... ) : $item;
	$product = wc_get_product( $this->get_product_id( $posted, $action ) );
	if ( $product && $product !== $item->get_product() ) {
		$item->set_product( $product );
		if ( 'create' === $action ) { $quantity = isset( $posted['quantity'] ) ? $posted['quantity'] : 1; ... }
	}
	$this->maybe_set_item_props( $item, array( 'name', 'quantity', 'total', 'subtotal', 'tax_class' ), $posted );
	...
}
```

`WC_Order_Item_Product::set_product()` (WooCommerce 11.2 and later): a variation sets
`product_id = parent id, variation_id = variation id`; any other product sets `product_id = its id, variation_id = 0`.

So on an update (a stored line, pushed with its `id`): the line ends up bound to the product the named id
resolves to, if it resolves; otherwise it stays as stored. `quantity`, `subtotal`, `total` keep their stored
values unless posted. On a create, an omitted quantity is 1.

Current guard code, `includes/Services/Selling_Guard.php`:
- `line_view()` (L372–L418) takes `product_id` and `variation_id` each from the push, falling back to the
  stored item's value per field. VR1: a stored variation line pushed with a new `product_id` and no
  `variation_id` keeps the stored variation id, so the guard judges the stored variation, while WooCommerce
  binds the line to the new product with variation 0. Self-rebind: `variation_id` = a simple product's own
  id differs from the stored `0`, so the guard sees a rebound WooCommerce does not make. `sku` is not read at all.
- On a rebound it sets `$item = null` and keeps the stored id in `rebound`. From then on the line is judged
  as a new line: `line_model()` (L561) reads an omitted quantity as `qty( null )` = `'1'`, and
  `restore_line()` (L806) puts it back at `'1'`; it also `unset( $line['id'] )` (L803–L805) so wc/v3 creates
  the line, and a created line with no `quantity` gets 1. RB1 and RB2 follow from that.
- `quantities()` (L785) and `line_model()`'s stored branch read a stored line's omitted quantity as the
  stored one already; only the rebound path loses it.

Test helpers already in `Test_Selling_Guard_Codex_Findings.php` (reuse them, add no new fixture classes):
`product( $price )`, `variation()`, `open_sale( $product, $qty )` (returns `[ order_id, item_id ]`, money =
price × qty, pos_data price = the product's price), `push_line( $order_id, 'line_items', $line )`,
`create( $line )`, `g1_line( $product, $price, $qty, $subtotal, $total = null, $extra = [] )`,
`deny( $cap )`, `refusal( $permission )`, `money( $item )`, `only_item( $response )`.
The existing `test_g1_rebound_excl_subtotal_cut_without_discount_permission_is_refused` (L777) is the
pattern for a rebound test. Put the new tests together at the end of the class under a one-line comment
naming free#3029.

## Interfaces and constraints

1. Add one private static helper to `Selling_Guard`, placed directly above `line_view()`:

   ```php
   /**
    * The product wc/v3 binds a pushed line item to (get_product_id(), then wc_get_product()), or null when
    * the line names none that resolves: an `sku` first, a `product_id` when `variation_id` is empty, else a `variation_id`.
    *
    * @param array $line Pushed line item.
    */
   private static function bound_product( array $line ): ?\WC_Product
   ```
   Use `empty()` exactly as WooCommerce does. Do NOT read `sku`: `Order_Write_Payload::
   normalize_line_item_product_identity()` (includes/Sync/Order_Write_Payload.php L689) strips it from every
   product line before wc/v3, and on a misc line (product_id 0) it is a sentinel that resolves to nothing.
   The docblock says that in one clause instead of "an `sku` first".

2. In `line_view()`, replace the `$pid` / `$vid` / `$variation` derivation and the rebound block with:
   - `$product = self::bound_product( $line )`.
   - If `$product` resolves: `$pid` / `$vid` from it as `set_product()` does (variation → parent id and its
     id; otherwise its id and 0).
   - Else, on a stored line: the stored item's `get_product_id()` / `get_variation_id()` (no rebind).
   - Else, on a new line: keep today's fallback unchanged: `$pid` = the pushed numeric `product_id` or null,
     `$vid` = the pushed numeric `variation_id` or 0 (the view returns null when `$pid` is null, as now).
   - A stored line whose resolved `$pid` / `$vid` differ from the stored item's is a rebound: `$item = null`,
     `rebound` = the stored item id, as now.
   - Keep the existing comment's point (a deleted product leaves the item as stored) in one line.

3. Add a view key `'qty'`: the quantity an omitted `quantity` stands for: the stored item's `get_quantity()`
   on a stored line **and on a rebound** (read before `$item` is nulled), `null` on a new line. Update the
   `@return` array shape of `line_view()` to include `qty: int|float|null`.

4. `line_model()`: the omitted-quantity fallback becomes `$view['qty']`:
   `self::qty( $line['quantity'] ?? $view['qty'] )`; update its comment to say a rebound keeps the stored
   quantity too.

5. `restore_line()`: in the new-line / rebound branch read the quantity as
   `self::qty( $line['quantity'] ?? $view['qty'] )`; and on a rebound whose push omits `quantity`, write
   `$line['quantity'] = $view['qty']` (the stored value, unchanged type), because the restored line is
   created without its id and wc/v3 would create it at 1. Extend the docblock by one clause saying so.

6. Nothing else in `Selling_Guard.php` changes. Keep every signature. No new constants.

## Tests (add to `tests/includes/Services/Test_Selling_Guard_Codex_Findings.php`)

Each test Arrange / Act / Assert, named as below, assertions `( expected, actual )`, `assertSame`.
Every rebound push is `array( 'id' => $item_id ) + <line>` sent with `push_line()`. "Omit quantity" means
`unset` the `quantity` key that `g1_line()` adds. Read the order back with `wc_get_order( $order_id )` and
assert it has exactly one product line. A refused push answers 200 with a `refused` list; an accepted one
has no `refused` key (or an empty one: match what the existing tests assert).

All tests deny DISCOUNTS and PRICES unless the name says otherwise. Prices have no tax (no tax setup).

1. `test_rebind_quantity_omitted_one_unit_money_is_refused_and_restored_at_stored_quantity`:
   stored A at 10 × 3; B at 10. Push: rebound to B, quantity omitted, subtotal = total = `'10.00'`.
   Expect: `refused` contains DISCOUNTS; the line is B, quantity 3, money `['30.00','30.00']`.
2. `test_rebind_quantity_omitted_honest_money_is_kept_at_stored_quantity`:
   stored A at 10 × 3; B at 10. Push: rebound to B, quantity omitted, `'30.00'`.
   Expect: nothing refused; the line is B, quantity 3, `['30.00','30.00']`.
3. `test_rebind_return_line_quantity_omitted_flipped_money_is_refused`:
   stored A at 10 × −3 (money −30); B at 10. Push: rebound to B, quantity omitted, `'10.00'`.
   Expect: `refused` is not empty; the line is B, quantity −3, `['-30.00','-30.00']`.
4. `test_rebind_variation_id_naming_the_simple_product_is_not_a_rebound`:
   stored A at 10 × 3. Push: `product_id` A, `variation_id` = A's id, quantity omitted, `'10.00'`.
   Expect: `refused` contains DISCOUNTS; the line is A (same item id as stored), variation 0, quantity 3,
   `['30.00','30.00']`.
5. `test_rebind_variation_line_to_product_with_variation_id_omitted_is_judged_as_that_product`:
   stored line of `variation()` × 1 (its price, call it V); B at 25 (V must differ from 25: assert it in Arrange).
   Push: `product_id` B, no `variation_id` key, quantity 1, money = V, the line's pos_data as for the variation.
   Expect: `refused` is not empty; the line is B, variation 0, quantity 1, `['25.00','25.00']`.
6. `test_rebind_sku_on_a_product_line_does_not_rebind`:
   stored A at 10 × 3; B at 25 with a unique sku you set. Push: `product_id` A, `sku` = B's sku, quantity 3,
   `'30.00'`. Expect: nothing refused; the line is A (same item id), quantity 3, `['30.00','30.00']`.
7. `test_rebind_quantity_omitted_with_permissions_is_kept_as_pushed`:
   as test 1 but nothing denied. Expect: nothing refused; the line is B, quantity 3, `['10.00','10.00']`
   (WooCommerce's own behaviour when the guard does not apply).

Write the fix and the tests together; you do not need to run anything at the base commit (the reviewer
checks the tests against the unpatched guard). If a test's expectation above does not hold after the fix,
STOP and report which, with the response it got, under QUESTIONS: do not change the expectation to fit.

## Do not

- Change `judge*()`, `price_needs()`, `remove_rebound()`, `quantities()`, `reference()`, `catalogue()`.
- Add an option, a filter, a constant, a flag, a table or meta.
- Add a WooCommerce-version branch (the plugin follows WooCommerce 11.2+'s `set_product()`).
- Refactor or reformat code outside the lines above.
- Edit the CHANGELOG or any doc.
- Create plan, notes or scratch files.
- Commit or push.
- Read a GitHub issue, PR or comment raw (ADR 002).

## Pre-authorised actions

- Edit the two in-scope files.
- Run the acceptance commands below (they talk to the running Docker wp-env; network is on).
- Run `vendor/bin/phpcbf` on the two in-scope files inside tests-cli before phpcs.

## Budget

- Max non-test lines changed: 70
- Max total lines changed: 420

If you are about to exceed either, STOP and report why instead of continuing.
Splitting the work across more files does not raise the budget.
The budget is a stop rule, not a target: if the work is about to exceed it,
stop and report the overrun and its reason under NOT DONE. Never strip
tests, comments or formatting to fit.
Run every acceptance command in the foreground and wait for its exit code.
The launcher grants the machine's test slot per command: wrap each phpunit
run in `test-slot-run` as below.

## Acceptance criteria (runnable)

wp-env is already running for this worktree (WooCommerce 11.3.2, composer deps installed in tests-cli).
`WPENV=/Users/claude/.claude/jobs/b7c35514/tmp/wpenv/node_modules/.bin/wp-env` — write it out literally in
each command.

```sh
test-slot-run --wait 600 /Users/claude/.claude/jobs/b7c35514/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Services/Test_Selling_Guard_Codex_Findings.php --filter 'rebind'
test-slot-run --wait 600 /Users/claude/.claude/jobs/b7c35514/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Services/Test_Selling_Guard_Codex_Findings_HPOS.php --filter 'rebind'
test-slot-run --wait 600 /Users/claude/.claude/jobs/b7c35514/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Services --test-suffix .php --filter 'Selling_Guard'
test-slot-run --wait 600 /Users/claude/.claude/jobs/b7c35514/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Sync/Test_Rest_Dispatch_Selling_Permissions.php
/Users/claude/.claude/jobs/b7c35514/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpcs includes/Services/Selling_Guard.php tests/includes/Services/Test_Selling_Guard_Codex_Findings.php
```

The first two must show 11 tests each (the pre-existing `rebound` test does not match `rebind`), all passing. Check the `Tests:` count of the third: it must be
non-zero and have no failures.

## Reviewer reruns (not for Codex)

- The full PHP suite once on the PR head (`pnpm run test:unit:php` equivalent through the same wp-env).
- Mutation checks: revert each of steps 2, 3/4, 5 in turn and confirm a named test fails.

## Environment

- Network: yes (Docker socket for wp-env)
- Writable outside the worktree: `~/.wp-env` (wp-env run may write its cache)
- wp-env running for this worktree, composer deps installed; do not start, stop or destroy it.

## Output expected

End with the report format from ~/.codex/AGENTS.md (STATUS / CHANGED / ACCEPTANCE / NOT DONE / QUESTIONS /
NOTES / BEHAVIOUR CHANGES). If the spec is ambiguous or wrong, stop and put the question under QUESTIONS.
Do not guess. A remark that did not stop the work goes under NOTES and STATUS stays done.
