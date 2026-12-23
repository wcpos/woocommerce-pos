# Spec 625-A: the v2 push judges prices, custom lines and taxes (woocommerce-pos, lane `next`, roadmap#625)

Read these first, in this order:
- `/Users/claude/.claude/jobs/6aeb525c/tmp/perm/impl-common.md`: the ground rules. They are binding.
- `/Users/claude/.claude/jobs/6aeb525c/tmp/perm/spec.md` §6: the contract. A paid sale is kept and flagged; on an open sale only the disallowed change is refused.
- `/Users/claude/agent/handoff/perm-625-626-map/MAP.md` §1: the #2952 pattern you copy.
- Commit `44173693` (PR #2952): `includes/Services/Selling_Guard.php`, the two call sites in `Order_Writer`, and the test file. This spec extends that work; it does not redesign it.

**Branch:** `feat/625-price-line-tax-guards`, cut from `origin/next` (base when written: `7f185cf2`).
- First commit: copy this file to `.claude/specs/2026-12-08-625-a-price-line-tax-guards/SPEC.md`.
- **wp-env ports:** put `{"port": 8968, "testsPort": 8969}` in `.wp-env.override.json` at the worktree root. The file is gitignored; never commit it.
- **Wall clock:** 3 hours.

## Goal

A POS user who lacks one of three permissions can no longer make that change through a v2 order push (`/wcpos/v2/push/orders`, create or update):
- `edit_woocommerce_pos_prices`: raise a product line's price above its regular price, or change its regular price;
- `add_woocommerce_pos_custom_lines`: add a custom item, fee or shipping line, or change one's amount;
- `edit_woocommerce_pos_taxes`: change a line's tax class or tax status, a fee's tax fields, the sale's VAT exemption or its tax basis.

A product line priced below the reference is a **discount**, and is judged under the existing `apply_woocommerce_pos_discounts`.

The outcomes match #2952:
- **Open sale:** the change is restored in the forward, the rest of the push stands, and the ack carries `refused` (HTTP 200).
- **Sale with money:** the change is kept as pushed, with `kept: true` in the ack, plus one order note and one POS log line for each permission, through the existing `report_kept_selling_changes`.
- **User with every permission:** nothing changes, not even the ack's keys.

## Stakes

**High.** This is a money path: it changes what a sale is saved at. The failures that matter:
1. **A false refusal on a normal sale.** The worst one: a cashier without the permissions cannot sell at catalogue prices, a catalogue sale item reads as a discount, or the echo of a stored order is refused.
2. **A hole.** A change the permission covers gets through on an open sale.
3. **A paid sale altered.** Never restore on a sale with money.
4. **Bad money after a restore.** A restored line must carry consistent price, subtotal and total.
5. **A stale push answered with a refusal.** It must get the 409.

### Combination table (every row has a named test that must run)

| # | Sale state | Op | What the push carries | Capabilities | Expected | Test |
|---|---|---|---|---|---|---|
| 1 | open | update | line price raised above regular, qty 2→3 | no prices | 200; `refused` = [price, kept false]; qty 3 saved, price and subtotal back to stored unit × 3; no note, no log | R1 |
| 2 | open | update | line price lowered | no discounts | 200; `refused` = [discount, kept false]; line restored | R2 |
| 3 | paid (`pos-partial`) | update | line price raised | no prices | 200; saved as pushed; `refused` = [price, kept true]; 1 note, 1 log line | R9 |
| 4 | open | create | lines at catalogue prices, one a catalogue sale item | none of the five | 200; no `refused` key; saved as pushed | R3 |
| 5 | open | create | line priced below catalogue | no discounts | 200; `refused` = [discount]; line priced from catalogue | R4 |
| 6 | open | update | regular price changed, price raised, plus a quick discount | no discounts, no prices | 200; `refused` = [discount, price], one entry each, registry order | R6 |
| 7 | open | update | regular changed and price lowered | no discounts, has prices | 200; `refused` = [discount]; whole line restored | R7 |
| 8 | open | update | pos_data unchanged, subtotal lowered | no discounts | 200; `refused` = [discount]; subtotal restored | R8 |
| 9 | open | update | new custom item, qty change on a product line | no custom lines | 200; `refused` = [custom]; custom item dropped, qty saved | R10 |
| 10 | open | update | new fee and new shipping line | no custom lines | one custom entry; both dropped | R11 |
| 11 | open | update | stored fee amount changed | no custom lines | `refused` = [custom]; amount restored | R12 |
| 12 | open | update | label-only changes to a fee, a shipping line and a custom item | none of the five | 200; no `refused`; labels saved | R13 |
| 13 | open | update | store coupon plus new fee | no coupons, no custom lines | `refused` = [coupon, custom]; both dropped | R15 |
| 14 | open | update | line tax status set to `none` | no taxes | `refused` = [tax]; tax status restored | R16 |
| 15 | open | update | line tax class changed | no taxes | `refused` = [tax]; class restored | R17 |
| 16 | open | update | VAT exempt and tax basis changed | no taxes | one tax entry; both restored | R18 |
| 17 | open | create | VAT exempt `yes` | no taxes | `refused` = [tax]; not exempt | R19 |
| 18 | open | update | price raise, new fee, tax status `none` | all five | ack keys exactly `document`, `currentRevision`; all saved | R20 |
| 19 | open | update, stale `baseRevision` | price raise | no prices | 409 `woo_rxdb_sync_conflict`; no `refused`; nothing saved | R21 |
| 20 | open | update | the stored document echoed back unchanged | none of the five | 200; no `refused` | R22 |
| 21 | n/a | n/a | stored tip fee with a changed total | no custom lines, no taxes | not refused | U3 |
| 22 | paid | any | judges called with `$paid` true | none | forward untouched; entries `kept: true` | U6 |

Every route test runs on posts and on HPOS. The HPOS subclass inherits it.

## In scope

- `includes/Services/Selling_Guard.php`: add three constants, `judge()`, `judge_prices()`, `judge_custom_lines()`, `judge_taxes()` and private helpers. `judge_coupons()` is unchanged.
- `includes/API/V2/Writers/Order_Writer.php`: the two call sites only, L85 and L671. Replace `Selling_Guard::judge_coupons(` with `Selling_Guard::judge(`, with the same arguments. Nothing else in this file changes.
- Tests:
  - `tests/includes/Sync/Test_Rest_Dispatch_Selling_Permissions.php`: add tests R1–R22 and their helpers. `Test_Rest_Dispatch_Selling_Permissions_HPOS.php` inherits them; do not edit it.
  - `tests/includes/Services/Test_Selling_Guard.php`: new, tests U1–U6.
- `tests/includes/Services/Test_Permission_Enforcement_Registry.php`: touch it **only if it exists on your base**. If it does, remove `edit_woocommerce_pos_prices`, `add_woocommerce_pos_custom_lines` and `edit_woocommerce_pos_taxes` from its `ALLOW_UNENFORCED` list.
- `.claude/specs/2026-12-08-625-a-price-line-tax-guards/SPEC.md`: new.

## Out of scope (do not touch)

- `Write_Controller.php`: the `refused` envelope already exists (L519, `respond()`).
- `report_kept_selling_changes`, `Order_Notes`, `Logger`.
- `Order_Write_Payload`, `Pushable_Document`, `lines_changed`, `money_gate`.
- `Permission_Registry`: the rows already exist with their grants. No `guards` key (decision Q1).
- `Auth`, the capability list served to the app.
- Void, refund, reopen, order status, reassignment (specs B, C, D).
- The v1 lane and `wc/v3` under a token: deferred; the lane gate covers them.
- Pro, CI, lockfiles.

## Context (origin/next `7f185cf2`)

**Call sites**
- `Order_Writer::prepare_create` L84–86 (`judge_coupons( null, $forward, false )`, "a create is always the open case") and L102 (`'selling_refused' => $judged['refused']`).
- `prepare_order_update_after_read` L670–672: judged under the order lock, after the revision check, before `lines_changed()` (L757), `money_gate()` (L762) and the coupon recalculation (L783). `$paid` is `Ledger::instance()->sale_state( $order )->has_money()`. Context at L752.

**Reporting**
- `after_update` L319 → `report_kept_selling_changes` L330–345. It is generic over any entry with `kept`.
- The ack: `Write_Controller` L519 and `respond()`.

**The forward on update** (`Order_Write_Payload::for_update`, L96–113)
- Stored lines carry their `id`. `reconcile_order_item_ids` fills it from `_woocommerce_pos_uuid`.
- `drop_unchanged_line_identity` (L833) unsets `product_id` and `variation_id` from a line whose binding is unchanged. So a stored line may arrive without `product_id`; take the product id from the stored item.
- `remove_omitted_order_items` (L880) appends removal markers:
  - `{id, product_id: null}` for line items;
  - `{id, name: null}` for fees;
  - `{id, method_id: null}` for shipping.
  - An integer `quantity: 0` also removes a line.
- **The tip.** `without_internal_item_meta` strips `Ledger::TIP_FEE_META_KEY` (`'_wcpos_tip_payment_id'`, Ledger.php:42; `SERVER_ITEM_META`, Order_Write_Payload L70) from every pushed line. So a pushed **new** fee can never be a tip. The tip is recognised only on the **stored** fee: `'' !== (string) $item->get_meta( Ledger::TIP_FEE_META_KEY )` (set by `Ledger::tip_fee`, L1136–1143).
- **The forward on create** (`for_create`) has no ids, and every line is new. A custom item is a line item with `product_id` exactly `0` (numeric, not null; `normalize_line_item_product_identity` L676).

**Line price data** (app facts, monorepo worker, 8 Dec)
- Each line carries item meta `_woocommerce_pos_data`: a JSON string or an array, decoded by `Meta_Normalizer::decode_to_array`, with keys `price`, `regular_price`, `tax_status` and others.
- The line's `subtotal` and `total` are `pos_data.price × quantity`, ex-tax. Only coupons keep `subtotal` and lower `total`.
- A % key and a typed lower price look the same on the wire.
- The wc/v3 line `price` field is read-only and ignored. Never compare it.
- `Order_Write_Payload::pos_data_changed` (L288) shows how a pushed entry is matched: by key `_woocommerce_pos_data`, or by the stored row's meta id.

**Where these fields are read**
- `Orders::order_item_after_calculate_taxes` (Orders.php L1212): `pos_data.tax_status === 'none'` zeroes the line's taxes.
- `Orders::get_tax_location` (L1115): the basis is order meta `_woocommerce_pos_tax_based_on` (`billing`, `shipping` or `base`).
- WooCommerce zeroes taxes when order meta `is_vat_exempt` is `yes`.
- Both order meta keys are on the revision allow-list (`Order_Serializer` L57, L59), so they survive `without_foreign_meta`.

**Money comparison.** `Payments\Contract\Money::minor( $v )` gives `(int) round( (float) $v * 10 ** wc_get_price_decimals() )`.

## The rules (build exactly these)

**Tolerance.** Two money values are equal when `Money::minor()` gives the same integer for both, at the store's price decimals. So with 2 decimals, `10.004` equals `10` and `10.006` does not. A non-numeric value on either side means **no signal**: that comparison is skipped, and wc/v3's own validation answers it.

**Early exit.** Each judge first checks whether the current user holds every capability it can refuse. If so, it returns `forward` untouched and `refused` empty, before any product lookup.

**Which lines are judged.**
- A **stored** line is a forward line whose `id` is numeric and resolves, through `$stored->get_item( (int) $id )`, to an item of the matching class: `WC_Order_Item_Product`, `WC_Order_Item_Fee` or `WC_Order_Item_Shipping`.
- Any other line is **new**. On create every line is new, because `$stored` is null.
- A **removal marker** is never judged: removing a line needs no permission.
- A stored line whose judged fields all compare equal is unchanged, and is skipped, as #2952 skips stored coupons.
- **Effective product id.** The posted `product_id` when it is numeric; otherwise the stored item's `get_product_id()`; otherwise none.
  - A line item whose effective product id is `0` is a **custom item**.
  - A stored product line whose posted `product_id` or `variation_id` differs from the stored binding is **rebound**, and is judged as a new line of the posted product.
  - A stored product line posted with `product_id: 0` is judged as a new custom item.

**Paid (`$paid` true).** Judge the same way, but change nothing in the forward. Every entry has `kept: true`.

**Entries.** Every judge writes one entry per permission, never one per line:

| Permission | Code | Message |
|---|---|---|
| `edit_woocommerce_pos_prices` | `wcpos_price_not_permitted` | "You are not allowed to change prices." |
| `add_woocommerce_pos_custom_lines` | `wcpos_custom_line_not_permitted` | "You are not allowed to add custom items, fees or shipping." |
| `edit_woocommerce_pos_taxes` | `wcpos_tax_not_permitted` | "You are not allowed to change tax." |
| `apply_woocommerce_pos_discounts` | `wcpos_discount_not_permitted` | "You are not allowed to give discounts." (existing) |

Messages are wrapped in `__( …, 'woocommerce-pos' )`. Codes are fixed and already sent to the app team: never rename them.

### `judge_prices`: product lines (effective product id > 0)

**Reference** `(P_ref, R_ref)`:
- **Stored, not rebound:**
  - `P_ref` and `R_ref` are the stored line's decoded `_woocommerce_pos_data` `price` and `regular_price`, when both are numeric.
  - Otherwise there is no pos_data reference, and only the subtotal check below runs.
- **New or rebound:**
  - The product is `wc_get_product( variation_id > 0 ? variation_id : product_id )`. If it does not resolve, skip the line.
  - `P_ref = $product->get_price()` (view context: the active price, a sale price included).
  - `R_ref = $product->get_regular_price()`, or `P_ref` when that is `''`.

**Pushed** `(P_push, R_push)`:
- The pushed line's `_woocommerce_pos_data` entry, decoded.
- A key the entry lacks, or a missing entry, takes the stored value on a stored line. On a new line it means no signal.

**Judgement**, in this order:
1. `R_push ≠ R_ref` → **prices**.
2. `P_push > max(P_ref, R_ref)` → **prices**. A rise that stays at or below the regular price is a smaller discount, and needs nothing.
3. `P_push < P_ref` → **discounts**. This is never "below regular": a catalogue sale item arrives below regular and equals `P_ref`.
4. **Subtotal check** (stored, not rebound only). It runs only when `P_push` equals `P_ref`, or there is no pos_data reference, **and** the line's tax class and pos_data tax status are unchanged in this push.
   - Let `q_s` be the stored quantity and `q_p` the pushed quantity (stored when not posted). Both must be > 0.
   - Let `expected = stored subtotal × q_p / q_s`.
   - If `subtotal` is posted and `minor(subtotal) < minor(expected)` → **discounts**.
   - If `minor(subtotal) > minor(expected)` → **prices**.
   - The tax-change exemption exists because in a tax-inclusive store a tax-status change moves the ex-tax subtotal; that move is judged by `judge_taxes`, not here.

**Restore** (open sale, and any of the line's needed capabilities missing): the **whole line's price** goes back.
- In the pushed pos_data, `price` and `regular_price` are set to the reference. If a stored line has no pos_data reference, drop the pushed `_woocommerce_pos_data` entry instead. Every other key in the entry is left alone.
- **Stored line:**
  - When `q_p == q_s`, `subtotal` and `total` are set to the stored `get_subtotal()` and `get_total()` strings.
  - Otherwise they are set to `wc_format_decimal( stored × q_p / q_s )`, with no rounding argument.
- **New line:** unset `subtotal` and `total`, so wc/v3 prices the new item from the catalogue (`wc_get_price_excluding_tax`, on its item-create path).
- Write the pos_data entry back in the form it arrived in: a string is re-encoded with `wp_json_encode`, an array stays an array.
- Only the missing capabilities are reported. So with discounts denied and prices held, a regular change plus a lower price reports `discount` only, and the whole line is restored.

### `judge_custom_lines`: custom items, fees, shipping

Capability: `add_woocommerce_pos_custom_lines`.

**What it judges**
- **New** custom item, fee or shipping line → **custom lines**.
- **Stored custom item.**
  - Its amount changed → **custom lines**. The amount is pos_data `price` or `regular_price` against stored, or the subtotal check above.
  - Name, sku and quantity changes are allowed.
- **Stored fee** (not a tip).
  - `total` changed (minor units) → **custom lines**.
  - A `name` change alone is allowed.
  - Tax fields are judged by `judge_taxes`.
- **Stored shipping line.**
  - `total` changed → **custom lines**.
  - `method_title`, `method_id` and `instance_id` changes are allowed: they move no money.
- **The stored tip fee** (`TIP_FEE_META_KEY` on the stored item) is skipped entirely, here and in `judge_taxes`. Name that in a comment citing decision Q5.

**Restore** (open sale)
- Unset each new line, then `array_values()` the collection. On create, an empty collection stays as an empty array.
- A stored fee or shipping line gets `total` set to the stored `get_total()`.
- A stored custom item gets its price fields restored exactly as in `judge_prices`.

**Not judged here.** A custom item's price is not judged by `judge_prices`: the custom-lines permission covers it, including a lower price on a stored custom item.

### `judge_taxes`

Capability: `edit_woocommerce_pos_taxes`.

**What it judges.** Each of these → **taxes**:
- **Line items**, stored lines (product or custom) and new product lines. New custom items are skipped: their tax fields come with adding them.
  - `tax_class`, when posted and scalar, against the reference: the stored `get_tax_class()`, or on a new line the product's `get_tax_class()`. Compared as strings.
  - pos_data `tax_status`, when the pushed entry has it, against the reference: the stored pos_data `tax_status`, or on a new line (or a stored line without one) the product's `get_tax_status()`, or `'taxable'` when no product resolves.
- **Stored fees** (not the tip): `tax_class` and `tax_status` against the stored values. New fees are skipped.
- **Order meta** from `forward['meta_data']`. The last entry with the key wins.
  - `is_vat_exempt`, compared as `wc_string_to_bool()` of a scalar. A non-scalar value is a change. Reference: the stored `get_meta( 'is_vat_exempt' )`, or `false` on create.
  - `_woocommerce_pos_tax_based_on`, compared as a trimmed string, on **update only**. Reference: the stored `get_meta()`. On create it is not judged; see Open questions, OQ1.

**Restore** (open sale)
- Line `tax_class`: set to the stored value, or unset on a new line.
- pos_data `tax_status`: set to the reference.
- The line's money: restored exactly as in `judge_prices`. In a tax-inclusive store the app recomputed the ex-tax subtotal for the new tax status, so tax and money go back together.
- Fee tax fields: set to the stored values.
- Meta entries: the stored value is written into every matching entry. When the stored value is `''`, or on create, the matching entries are removed and the list is re-indexed.

### `judge`: the one entry point

```php
public const PRICES       = 'edit_woocommerce_pos_prices';
public const CUSTOM_LINES = 'add_woocommerce_pos_custom_lines';
public const TAXES        = 'edit_woocommerce_pos_taxes';

/**
 * Run every selling judge on the forward, in order (coupons, prices, custom lines, taxes),
 * each on the forward the previous one returned.
 * @return array{forward: array, refused: list<array{permission: string, code: string, message: string, kept: bool}>}
 */
public static function judge( ?\WC_Order $stored, array $forward, bool $paid ): array;
public static function judge_prices( ?\WC_Order $stored, array $forward, bool $paid ): array;       // same return shape
public static function judge_custom_lines( ?\WC_Order $stored, array $forward, bool $paid ): array; // same return shape
public static function judge_taxes( ?\WC_Order $stored, array $forward, bool $paid ): array;        // same return shape
```

`judge()` merges the entries:
- **one per permission**, deduplicated by `permission`. Discounts can come from both `judge_coupons` and `judge_prices`;
- **in registry order**: discounts, prices, coupons, custom lines, taxes. Keep that order in a private constant, with a comment naming `Permission_Registry::entries()`. Test U1 pins it against the registry.

## Tests (write each first, show it fail, then implement)

### A. Route tests in `tests/includes/Sync/Test_Rest_Dispatch_Selling_Permissions.php` (posts; HPOS by inheritance)

**New helpers.** Reuse `push_envelope`, `order_revision`, `uuid_meta`, `deny`, `notes_starting`, `record_cash` and `refusal`.
- `make_pos_order( string $status, int $qty, string $price = '10', string $regular = '10' ): int`: like `make_order`, but the line carries `_woocommerce_pos_data` = `wp_json_encode( {price, regular_price, tax_status: 'taxable'} )`.
- `pos_line( int $item_id, string $price, string $regular, int $qty, array $extra = array() ): array`: `id`, `quantity`, `subtotal` and `total` = price × qty (formatted to 2 dp), and `meta_data` with the pos_data entry (`tax_status` taxable, overridable through `$extra`).
- Extend `refusal()` to the three new permissions with the codes and messages above.
- Every push uses the current `order_revision()` as `baseRevision`, except R21.

1. **R1** `test_selling_price_raise_open_sale_without_permission_restores_the_line`
   - Arrange: `make_pos_order( 'pos-open', 2 )`; deny prices.
   - Act: push `pos_line( id, '12', '10', 3 )`.
   - Assert:
     - 200;
     - `refused` === `[ refusal( prices, false ) ]`;
     - the item's quantity is 3;
     - the subtotal is `'30.00'` (`wc_format_decimal( …, 2 )`);
     - the stored pos_data `price` is `'10'`;
     - no "Kept without permission" note;
     - no log line containing `not_permitted`.
2. **R2** `test_selling_line_price_lowered_open_sale_without_discount_permission_is_a_discount`
   - Arrange: deny discounts.
   - Act: push price `'8'`, regular `'10'`, qty 2.
   - Assert: `refused` === `[ discount false ]`; subtotal `'20.00'`; pos_data price `'10'`.
3. **R3** `test_selling_create_at_catalogue_prices_without_any_permission_is_not_refused`
   - Arrange: product A at 10; product B with regular 10 and sale 8. Deny all five.
   - Act: create with A (pos_data 10/10, subtotal 10) and B (pos_data 8/10, subtotal 8).
   - Assert: 200; the ack has no `refused` key; B's subtotal is `'8.00'`.
4. **R4** `test_selling_price_below_catalogue_on_create_without_discount_permission_is_priced_from_the_catalogue`
   - Arrange: product at 10; deny discounts.
   - Act: create with pos_data 7/10, subtotal and total 7.
   - Assert: `refused` === `[ discount false ]`; the line subtotal is `'10.00'`; pos_data price `'10'`.
5. **R5** `test_selling_regular_price_change_without_price_permission_is_refused`
   - Act: push 10/12.
   - Assert: `refused` === `[ price false ]`; pos_data regular `'10'`.
6. **R6** `test_selling_price_edit_and_discount_in_one_push_report_each_permission_once_in_registry_order`
   - Arrange: deny discounts and prices.
   - Act: push the line at price `'9'`, regular `'12'`, plus `quick_line( '2' )` in `coupon_lines`.
   - Assert: `refused` === `[ discount false, price false ]`, two entries exactly; no coupons stored; the line is back at 10/10.
7. **R7** `test_selling_price_edit_with_only_one_permission_restores_the_whole_line`
   - Arrange: deny discounts only.
   - Act: push 9/12.
   - Assert: `refused` === `[ discount false ]`; pos_data is 10/10 again.
8. **R8** `test_selling_subtotal_lowered_with_unchanged_pos_data_is_a_discount`
   - Arrange: deny discounts.
   - Act: push pos_data 10/10, qty 2, subtotal and total `'14.00'`.
   - Assert: `refused` === `[ discount false ]`; subtotal `'20.00'`.
9. **R9** `test_selling_price_change_on_a_sale_carrying_a_payment_is_kept_and_reported`
   - Arrange: `make_pos_order( 'pos-open', 1 )`; `record_cash( '1.00' )`, which leaves `pos-partial`; deny prices; capture `wcpos_logging`.
   - Act: push 12/10, qty 1.
   - Assert:
     - 200; subtotal `'12.00'`;
     - `refused` === `[ price true ]`;
     - exactly 1 note starting "Kept without permission because the sale already carries a payment: You are not allowed to change prices.";
     - exactly 1 log line starting `WCPOS order #<id>: wcpos_price_not_permitted kept without edit_woocommerce_pos_prices because the sale carries a payment.`
10. **R10** `test_selling_custom_item_on_open_sale_without_permission_is_dropped`
    - Arrange: deny custom lines.
    - Act: push the stored line with qty 3 plus `{product_id: 0, name: 'Gift wrap', quantity: 1, subtotal: '5', total: '5', meta_data: [pos_data 5/5]}`.
    - Assert: `refused` === `[ custom false ]`; one line item, at qty 3.
11. **R11** `test_selling_fee_and_shipping_added_without_permission_are_dropped`
    - Act: push a new fee (`name` 'Service', `total` '5') and a new shipping line (`method_id` 'flat_rate', `total` '4').
    - Assert: `refused` === `[ custom false ]`, one entry; no fees and no shipping stored.
12. **R12** `test_selling_fee_amount_change_without_permission_restores_the_stored_amount`
    - Arrange: a stored fee 'Service' with total 5, added in Arrange directly on the order. Deny custom lines.
    - Act: push it with total `'7'`.
    - Assert: `refused` === `[ custom false ]`; fee total `'5.00'` (2 dp).
13. **R13** `test_selling_custom_line_label_only_change_is_not_refused`
    - Arrange: a stored fee, a shipping line and a custom item, all added in Arrange. Deny all five.
    - Act: rename the fee and the custom item, and change the shipping `method_title`, with amounts unchanged.
    - Assert: 200; no `refused`; the new names are stored.
14. **R15** `test_selling_custom_line_and_coupon_in_one_push_report_both`
    - Arrange: `store_coupon( 'store-coupon' )`; deny coupons and custom lines.
    - Act: push `coupon_lines [ {code: store-coupon} ]` plus a new fee.
    - Assert: `refused` === `[ coupon false, custom false ]`; no coupon and no fee stored.
15. **R16** `test_selling_tax_status_change_without_permission_is_restored`
    - Arrange: deny taxes.
    - Act: push pos_data with `tax_status` `'none'`.
    - Assert: `refused` === `[ tax false ]`; stored pos_data `tax_status` `'taxable'`; the line has non-empty taxes when the test enables a 10% standard rate in Arrange (`WC_Tax::_insert_tax_rate`).
16. **R17** `test_selling_line_tax_class_change_without_permission_is_restored`
    - Act: push `tax_class` `'reduced-rate'`.
    - Assert: `refused` === `[ tax false ]`; the item's tax class is `''`.
17. **R18** `test_selling_vat_exempt_and_tax_basis_change_without_permission_are_restored`
    - Arrange: the stored order has `_woocommerce_pos_tax_based_on` = `'billing'`; deny taxes.
    - Act: push meta `is_vat_exempt` `'yes'` and `_woocommerce_pos_tax_based_on` `'base'`.
    - Assert: `refused` === `[ tax false ]`, one entry; stored basis `'billing'`; `is_vat_exempt` not `'yes'`.
18. **R19** `test_selling_create_with_vat_exempt_without_permission_is_dropped`
    - Act: a create with meta `is_vat_exempt` `'yes'` and a catalogue line.
    - Assert: `refused` === `[ tax false ]`; the order meta `is_vat_exempt` is not `'yes'`.
19. **R20** `test_selling_every_permission_leaves_price_custom_line_and_tax_changes_and_the_ack_unchanged`
    - Arrange: no denials.
    - Act: push 12/10, a new fee, and `tax_status` `'none'`.
    - Assert: `array_keys( data )` === `['document', 'currentRevision']`; subtotal `'24.00'`; one fee; pos_data `tax_status` `'none'`.
20. **R21** `test_selling_stale_push_is_a_conflict_not_a_refusal`
    - Arrange: deny prices; take the revision, then change the order server-side (`set_customer_note`, then save).
    - Act: push 12/10 with the old revision.
    - Assert: 409; `code` `woo_rxdb_sync_conflict`; no `refused` key; pos_data price `'10'`.
21. **R22** `test_selling_echo_of_the_stored_document_without_any_permission_is_not_refused`
    - Arrange: `make_pos_order`, plus a stored fee, a shipping line and basis meta `'billing'`. Deny all five.
    - Act: push `order_document( $id )` as the payload.
    - Assert: 200; no `refused` key.
    - This is the false-refusal guard: if the document shape trips a judge, fix the judge, never the test.

### B. Unit tests in `tests/includes/Services/Test_Selling_Guard.php` (new, posts)

Arrange orders with `wc_create_order()` and saved items, a user set with `wp_set_current_user()`, and denials through `add_cap( $cap, false )`.

1. **U1** `test_judge_reports_permissions_in_registry_order`
   - Arrange: deny all five.
   - Act: a forward that trips all five.
   - Assert: `array_column( refused, 'permission' )` === the five capabilities in the order they appear in `array_column( Permission_Registry::entries(), 'capability' )`.
2. **U2** `test_judge_prices_compares_at_store_price_decimals`
   - Pushed price `'10.004'` against stored `'10'`: no entry.
   - Pushed `'10.006'` against regular `'10'`: a prices entry.
3. **U3** `test_judge_custom_lines_and_taxes_skip_the_stored_tip_fee`
   - Arrange: a stored fee with `TIP_FEE_META_KEY` = `'pay-1'` and total 2.
   - Act: a forward `fee_lines [ {id, total: '3', tax_status: 'taxable'} ]` with custom lines and taxes denied.
   - Assert: `refused` === `[]`; the forward is unchanged.
4. **U4** `test_judge_prices_skips_the_subtotal_check_when_the_line_tax_changes`
   - Arrange: taxes held, prices denied.
   - Act: unchanged pos_data price, `tax_status` `'none'`, a higher subtotal.
   - Assert: no prices entry.
5. **U5** `test_judge_with_every_permission_returns_the_forward_untouched`: `assertSame( $forward, judge(...)['forward'] )` for a forward with a price raise, a new fee and a tax change.
6. **U6** `test_judge_on_a_paid_sale_keeps_the_forward_and_marks_every_entry_kept`
   - Act: with `$paid` true and all five denied.
   - Assert: the forward is unchanged, and every entry has `kept === true`.

## Mutations (apply each, run the named test, see it fail, revert; record the output)

- **M1:** in `judge_prices`, use `get_regular_price()` as `P_ref` for new lines (the "below regular is a discount" trap). **R3** must fail.
- **M2:** delete the subtotal check. **R8** must fail.
- **M3:** delete the tip skip. **U3** must fail.
- **M4:** restore the forward even when `$paid`. **R9** must fail: subtotal `'10.00'`.
- **M5:** in `judge()`, concatenate the lists without deduplicating. **R6** must fail: two discount entries.
- **M6:** treat a stored fee's `name` change as an amount change. **R13** must fail.
- **M7:** skip the `is_vat_exempt` check when `$stored` is null. **R19** must fail.
- **M8:** compare money as `(float) $a !== (float) $b`. **U2** must fail.
- **M9:** in `Order_Writer::prepare_create`, pass `$paid = true`. **R4** must fail.

## Budget

- **Production code:** at most **350** added lines (aim for about 300) across `Selling_Guard.php` and `Order_Writer.php`. Stop and report if you exceed it.
- **Tests:** about 700 lines, not capped.

## Acceptance (impl-common: start wp-env outside the slot, wrap only the test run, `TEST_SLOT_PRIORITY=1`, Bash timeout 660000)

With `WPENV=/Users/claude/.claude/jobs/6aeb525c/tmp/wpenv/node_modules/.bin/wp-env`:

1. Start the environment: `$WPENV start`.
2. `TEST_SLOT_PRIORITY=1 ~/.claude/bin/test-slot-run --wait 600 $WPENV run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Services/Test_Selling_Guard.php`
3. The same wrapper with `tests/includes/Sync/Test_Rest_Dispatch_Selling_Permissions.php`, the whole file: #2952's tests and R1–R22.
4. The same wrapper with `tests/includes/Sync/Test_Rest_Dispatch_Selling_Permissions_HPOS.php`.
5. Regression, the same wrapper, one file per run:
   - `Test_Rest_Dispatch_Repush_Idempotency.php`
   - `Test_Rest_Dispatch_Line_Reconciliation.php`
   - `Test_Rest_Dispatch_Coupon_Lines.php`
   - `Test_Order_Write_Parity.php`

   All four are under `tests/includes/Sync/`.
6. If it exists: `tests/includes/Services/Test_Permission_Enforcement_Registry.php`.
7. Lint: `$WPENV run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpcs includes/Services/Selling_Guard.php includes/API/V2/Writers/Order_Writer.php tests/includes/Services/Test_Selling_Guard.php`
8. Clean up: `$WPENV destroy --force`. Leave the worktree clean.

Check that each run's `Tests:` count is non-zero.

## Do not

- Do not change the codes or messages of the existing discount and coupon entries, or `judge_coupons`.
- Do not add a registry `guards` key, a served field map, an option, meta or a table.
- Do not judge "price below regular" as a discount.
- Do not judge a removal marker.
- Do not judge the stored tip fee.
- Do not restore anything on a paid sale.
- Do not read the line's top-level `price`.
- Do not use `*_post_meta()` on an order (HPOS rule).
- Do not save inside a hook.
- Do not touch v1 or `wc/v3` controllers.
- Do not push, open a PR, or post on GitHub.

## Stop rule

Stop and report partial state:
- when the budget is exceeded;
- at 3 hours;
- when R22 cannot pass without weakening a rule above;
- when a #2952 test or a regression file fails for a reason you cannot trace to your change after two attempts.

## Known gaps (the owning worker files one issue for these and links it in the PR body)

1. **New lines' subtotal is not judged.** A new product line whose posted `subtotal` disagrees with its own pos_data price passes on the pos_data signal alone. The same goes for a stored line whose pos_data moved while its subtotal moved differently. Comparing a posted ex-tax subtotal with a catalogue price needs the order's tax location, and is not reliable in this PR.
2. **The tax basis is not judged on create** (OQ1).
3. **A stale catalogue reads as a price change.** A till holding a stale catalogue (the merchant changed a price after the till's last pull) pushes a new line at the old price. For a user without the matching permission this is restored to the current catalogue price and reported as a discount or price change. That is accepted: the store's price is the truth.

## Open questions (build the default)

- **OQ1. Tax basis on create.** Free has no per-store reference at `prepare_create`: Pro overrides the basis per store, and the request's store is not passed to the writer.
  - **Default:** not judged on create; judged on update against the stored meta.
  - A ruling to judge it later is a follow-up that passes the store into `prepare_create`.

## Pro handoff

None in this PR. Pro adds no push lane for these fields. Its own refund routes are spec C's. The `wcpos_item_is_on_sale` filter is unaffected.

## Rulings on the open questions (worker, 8 Dec 20:05; overrides OQ1's default and Known gap 2)

- **OQ1: judge the tax basis on create too.** The reference exists in Free: `wcpos_get_store( <the payload's _pos_store id, or the default store when it is absent> )->get_tax_based_on()`. Pro filters `wcpos_get_store`, so the per-store basis comes through the same call. Compare the payload's `_woocommerce_pos_tax_based_on` (trimmed string) with it. On a mismatch without the capability, refuse restorably with `wcpos_tax_not_permitted` and write the store's basis. If the store cannot be resolved, fall back to the default store.
- Add to the combination table and tests: create with the matching basis (allowed, no refusal), create with a different basis without the capability (refused, restored to the store's basis), create with a different basis with the capability (kept), and create with no basis key (no refusal). Add one mutation that skips the create judgement and fails the refused case.
- Known gap 2 is closed by this ruling; do not file it. The production line cap rises to 380.
