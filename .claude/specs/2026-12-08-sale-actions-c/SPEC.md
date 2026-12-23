# Spec 626-C: the void, refund, reopen and order-status permissions on the v2 write paths (woocommerce-pos, lane `next`, roadmap#625/#626 slice C)

Read these first, in this order:
- `/Users/claude/.claude/jobs/6aeb525c/tmp/perm/impl-common.md`: the ground rules, which bind you.
- `/Users/claude/.claude/jobs/6aeb525c/tmp/perm/specw-common.md`: the settled facts, including the refusal shapes, the fixed codes, the "You are not allowed to …" message form and the registry rows.
- This file. It is the whole job. Where it and your reading of the code disagree, stop and report. Do not pick a side.

Branch: `feat/626-void-refund-reopen-status`, cut from `origin/next`. The spec was written against `7f185cf2`. Record the SHA you cut from in your report.

Copy this file into `.claude/specs/2026-12-08-sale-actions-c/SPEC.md` as your first commit.

wp-env ports: 8970 / 8971, set in `.wp-env.override.json` as impl-common describes.

## Goal

Four capabilities are already registry rows, granted by the activator. Nothing on base enforces them yet. After this branch, each one gates its action on the v2 write paths:

| Capability (registry row) | What it gates | Refusal (WP_Error, HTTP 403) |
|---|---|---|
| `void_woocommerce_pos_sales` (`void_sales`, `Permission_Registry.php` ~L198) | A push that deletes a sale or moves it to `cancelled` | `wcpos_void_not_permitted`, "You are not allowed to void sales." |
| `refund_woocommerce_pos_sales` (`refund_sales`, ~L208) | `POST /wcpos/v2/orders/{id}/payments/{uuid}/refund`, and Pro's refund routes through one public helper | `wcpos_refund_not_permitted`, "You are not allowed to refund sales." |
| `reopen_woocommerce_pos_sales` (`reopen_sales`, ~L218) | A push that moves a locked sale (paid, completed, cancelled, failed) back to an open status | `wcpos_reopen_not_permitted`, "You are not allowed to reopen or edit a completed sale." |
| `edit_woocommerce_pos_order_status` (`order_status`, ~L228) | Every other status change a push makes | `wcpos_order_status_not_permitted`, "You are not allowed to change an order's status." |

All four are **rejected mutations**, not refused entries (Q3). The push answers the WP_Error the same way it answers `reopen_required` today (`Order_Writer::money_gate`, L817–831): the mutation fails, nothing is written, and there is no `refused[]` entry and no HTTP 200. The app shows AUTH201 on the 403.

WP Admin is out of scope (Q9). So are v1, wc/v3 and wc/v4. Those are lane-gated by a separate PR, which answers `wcpos_lane_restricted`.

## Stakes

This is **High**, a money path. The failures that matter:
- A cashier without the void capability can cancel or delete a sale that has items.
- A cashier without the refund capability can give money back. A void of a sale with money returns money too: see OQ1.
- A cashier without the reopen capability can move a completed sale back to an open status, edit it and take a new payment.
- The ordinary till flow breaks for a cashier who lacks a capability they should not need:
  - a new cart, park, checkout or payment;
  - deleting an empty cart;
  - un-parking a `pending` sale to `pos-open`;
  - a payment void on one leg.
- A stale push answers 403 instead of 409, so the app cannot tell "re-read" from "not allowed".
- A refusal writes anything: an order field, a note, a ledger row or a command-log entry.

### Combination table

Every row has a test in §Tests that must run on both posts and HPOS storage. "Actor" means the test user, with one capability removed through `deny()`.

| # | Combination | Expected | Test |
|---|---|---|---|
| 1a | Open sale with items and no money; push `cancelled`; actor without VOID | 403 `wcpos_void_not_permitted`. Order still `pos-open`, items unchanged | T1 |
| 1b | Same, actor with VOID | Mutation applies. Order `cancelled` | T2 |
| 1c | Open sale with items and no money; push DELETE; actor without VOID | 403 `wcpos_void_not_permitted`. Order still exists and is not trashed | T3 |
| 1d | Empty open cart, no items, no money; DELETE; actor without VOID (Q14) | Applies (not a void) | T4 |
| 1e | Empty open cart; push `cancelled`; actor without VOID (Q14) | Applies | T5 |
| 1f | Open sale with items; push `cancelled`; actor without VOID but with ORDER_STATUS | 403 `wcpos_void_not_permitted`. ORDER_STATUS does not stand in for VOID | T6 |
| 2a | Split payment: one cash leg captured, sale `pos-partial`; push `cancelled`; actor with VOID, without REFUND (OQ1 default) | 403 `wcpos_refund_not_permitted`. Ledger row unchanged | T7 |
| 2b | Same, actor with VOID and REFUND | Passes this guard. Whatever the existing path answers is unchanged: assert it equals the answer with no guard (see T8) | T8 |
| 2c | Split payment, between legs; actor without VOID; payment void of the pending second leg (`/payments/{uuid}/void`) (Q13) | 200, leg voided. The payment void is not a sale void | T9 |
| 3a | Paid sale; wc refund created; actor without REFUND posts `/payments/{uuid}/refund` | 403 `wcpos_refund_not_permitted`. No ledger change, no command-log entry | T10 |
| 3b | Same, actor with REFUND | 200, refund allocated (as `test_refund_of_that_row_is_allowed`) | T11 |
| 3c | After 3b, actor without REFUND reprints: `GET /wcpos/v1/receipts/{id}` | 200. A reprint is not a refund | T12 |
| 4 | Payment void allowed versus sale void refused, same actor without VOID, same order: void a pending row (200), then push `cancelled` with items left (403) | as stated | T9 + T13 |
| 5a | Till flow: create with `pos-open`; actor without ORDER_STATUS | Applies | T14 |
| 5b | Till flow: stored `pending` (parked by status), push `pos-open`; actor without ORDER_STATUS and without REOPEN | Applies (un-park; not a reopen, because `pending` is not locked) | T15 |
| 5c | Manual status: stored `pos-open`, push `on-hold`; actor without ORDER_STATUS | 403 `wcpos_order_status_not_permitted` | T16 |
| 5d | Manual status: stored `pos-open`, push `pending`; actor without ORDER_STATUS | 403 `wcpos_order_status_not_permitted` | T17 |
| 5e | Manual status on create: create with `on-hold`; actor without ORDER_STATUS | 403 `wcpos_order_status_not_permitted`. No order created | T18 |
| 5f | Echoed status: stored `pos-open`, push `pos-open` with a line change; actor without ORDER_STATUS | Applies (no status change) | T19 |
| 6a | Completed sale; push `pos-open`; actor without REOPEN | 403 `wcpos_reopen_not_permitted`. Order still `completed` | T20 |
| 6b | Same, actor with REOPEN | Applies: reopened, as on base | T21 |
| 6c | Completed sale; push `pos-open` together with a line edit (D3); actor without REOPEN | 403 `wcpos_reopen_not_permitted`. Nothing changed. Not 422 `reopen_required` | T22 |
| 6d | Completed sale; push `pending`; actor without REOPEN but with ORDER_STATUS | 403 `wcpos_reopen_not_permitted` (exactly one permission per case) | T23 |
| 6e | Completed sale; push `cancelled`; actor with VOID, without REFUND (OQ1) | 403 `wcpos_refund_not_permitted` | T24 |
| 6f | Capability present for every row above | covered by 1b, 2b, 3b, 6b | — |
| 7a | Stale push (wrong `baseRevision`) of `cancelled`; actor without VOID | 409 `woo_rxdb_sync_conflict`, not 403 | T25 |
| 7b | Stale DELETE; actor without VOID | 409 `woo_rxdb_sync_conflict`, not 403 | T26 |
| 7c | Stale refund command (wrong `revision`); actor without REFUND | 409 `wcpos_revision_stale`, not 403 | T27 |

## Classification (the rule the code implements)

These definitions apply throughout:
- **Stored**: the order read under the write lock.
- **Target**: `$forward['status']` after `Pushable_Document::shape()`, with the `wc-` prefix already stripped. An echoed non-pushable status has already been dropped. Absent or `''` means no status in the push.
- **State**: `Ledger::instance()->sale_state( $stored )`.

Evaluate the steps in this order. The first that matches decides the case, so each case falls under exactly one permission (or two for OQ1).

1. **Delete** (push DELETE, trash or force):
   - If the sale is an **empty cart**, it is exempt.
   - Otherwise it needs VOID. If `$state->has_money()`, it also needs REFUND (OQ1).
2. **No change**: the target is absent, or equal to the stored status. Exempt. On create, an absent target is exempt (the app always sends `pos-open`; an absent status is WooCommerce's default, not a cashier's choice).
3. **Void**: the target is `cancelled`.
   - If the sale is an empty cart, it is exempt.
   - Otherwise it needs VOID, and also REFUND when the stored sale `has_money()` (OQ1).
   - On create there is no stored sale, so it needs only VOID unless the sale is an empty cart.
4. **Reopen**: the stored sale exists and `$state->reopens( $target )`. It needs REOPEN.
   - Use `Sale_State::reopens()` (the money question). Do not use `enters_pos_cart()` (on `main` only, the audit question); its own docblock says the two disagree. `enters_pos_cart()` would wrongly refuse `pending` → `pos-open`.
5. **Till flow**: the target is `pos-open` (the stored sale is unlocked, because step 4 did not match; or this is a create). Exempt.
6. **Order status**: anything else. Today that means `pending` or `on-hold` on an unlocked stored sale, or on create. It needs ORDER_STATUS.

**Empty cart** (Q11, Q14) holds when both of these are true:
- there is no stored order, or the stored order is `$state->open()`, `! $state->has_money()`, and has no `line_item`, `fee` or `shipping` items;
- for a push (not a delete), the forward's `line_items`, `fee_lines` and `shipping_lines` are each absent or empty.

When more than one capability is missing, the order of checks is VOID, then REFUND.

## In scope

### `includes/Services/Sale_Action_Guard.php` (new)

`final class WCPOS\WooCommercePOS\Services\Sale_Action_Guard`.

The constants are the four capability names, as written in the registry:

```php
public const VOID         = 'void_woocommerce_pos_sales';
public const REFUND       = 'refund_woocommerce_pos_sales';
public const REOPEN       = 'reopen_woocommerce_pos_sales';
public const ORDER_STATUS = 'edit_woocommerce_pos_order_status';
```

The public helper is the one Pro consumes (Q8). Its docblock says so and names Pro's refund routes as the consumer:

```php
/**
 * Refuse a refund the current user may not make: 403 `wcpos_refund_not_permitted`, or null.
 * Pro's refund routes call this before they create or allocate a refund.
 * The order is in the signature so a per-store scope (#631) can join without a change in Pro.
 */
public static function refund_refusal( \WC_Order $order ): ?\WP_Error
```

Today `refund_refusal()` reads only `current_user_can( self::REFUND )`. `$order` is unused for now: give it a phpcs ignore with the reason, or use `unset( $order )` with a comment.

There are two `@internal` judges, called only by `Order_Writer`:

```php
/** @internal The status/void judgement for a push update or create. Null = allowed. */
public static function judge_push( ?\WC_Order $stored, ?Sale_State $state, array $forward ): ?\WP_Error

/** @internal The void judgement for a push delete. Null = allowed. */
public static function judge_delete( \WC_Order $stored, Sale_State $state ): ?\WP_Error
```

Each judge implements §Classification and returns the first refusal, or null.
- Every refusal is `new \WP_Error( <code>, __( <message>, 'woocommerce-pos' ), array( 'status' => 403 ) )`, using the codes and messages in §Goal. Build the four errors in one private helper.
- Keep the empty-cart test in a private helper shared by both judges.
- No hooks, no state, no logging.

### `includes/API/V2/Writers/Order_Writer.php`

- **`prepare_create`** (L71): right after `$forward = $this->document->shape( $payload )` and its error return, and before `Selling_Guard::judge_coupons` (L85):
  ```php
  $refusal = Sale_Action_Guard::judge_push( null, null, $forward );
  if ( $refusal ) { return $refusal; }
  ```
- **`prepare_order_update_after_read`** (L664):
  - Hoist `$state = $order ? Ledger::instance()->sale_state( $order ) : null;` to just after the shape error return.
  - Call `Sale_Action_Guard::judge_push( $order ?: null, $state, $forward )` there and return its refusal, before `judge_coupons` (L671). The 403 must come before every 422 from `money_gate`.
  - Reuse `$state` for the `has_money()` argument at L671 and for the `$reopens` / `money_gate` block (~L758–762), in place of the second `sale_state()` call. Do not change what any of those compute.
- **`delete`** (L353): when `$order` exists, compute `$state` once. Call `Sale_Action_Guard::judge_delete( $order, $state )` first, then `$state->in_motion()` with the existing refusal. A missing order keeps today's path.

The stale check runs before `context_factory()` and before `$writer->delete()` (`Write_Controller.php` L494–504 and L570–572), so a stale push answers 409 with no change here. Do not move any check in `Write_Controller`.

### `includes/API/V2/Payments_Controller.php`

`refund_item` (L406): before `provider_item`, run:

```php
$order = $this->get_order( (int) $request['id'] );
if ( ! is_wp_error( $order ) ) {
	$refusal = Sale_Action_Guard::refund_refusal( $order );
	if ( $refusal ) { return $refusal; }
}
```

A `get_order` error falls through to `provider_item`, which answers it as today.

The handler runs inside `Command_Log::run` (`includes/Payments/Contract/Command_Log.php:94`). So conflict (422), replay and stale (409) all come first. A WP_Error answer stores no entry. Note in the docblock that a replay of a refund already made answers its stored result even after the capability is removed; that is the command contract, not a bypass.

### Tests (new files)

- `tests/includes/Sync/Test_Rest_Dispatch_Sale_Actions.php`, plus `tests/includes/Sync/Test_Rest_Dispatch_Sale_Actions_HPOS.php`.
  - Copy the pair pattern of `Test_Rest_Dispatch_Selling_Permissions.php` / `_HPOS.php`: base class `Sync_REST_Store_Test_Case`, `HPOSToggleTrait`, the setUp filter, and `test_hpos_storage_is_in_use`.
  - Copy the helpers you need from it (`push_envelope`, `order_document`, `order_revision`, `uuid_meta`, `make_order`, `product`, `deny`, `cash_payment`, `record_cash`) into this class, or into a trait in `tests/Helpers/` if both files need them. Do not edit the existing selling test.
- `tests/includes/API/V2/Test_Refund_Permission.php`: the payments refund route, using `Money_Route_Envelope` and `Ledger_Seed`, with a `storage_modes()` data provider as in `Test_Refund_Session_Binding.php` (posts and HPOS).
- `.claude/specs/2026-12-08-sale-actions-c/SPEC.md` (new; this file).

**Release-gate registry:** if `tests/includes/Services/Test_Permission_Enforcement_Registry.php` exists on your base, remove the four capabilities from its `ALLOW_UNENFORCED` list. It does not exist on `7f185cf2`; if it does not exist, do nothing.

## Out of scope

Do not touch these:
- `Write_Controller.php`.
- `Pushable_Document.php`.
- `Sale_State.php`.
- `Ledger.php`.
- `Command_Log.php`.
- `Selling_Guard.php`.
- `Unverified_Refund_Guard.php`.
- `Service_Groups.php`, `Init.php`: the guard has no hooks.
- `Permission_Registry.php` and `Activator.php`: the rows and the grant exist.
- Every V1 and wc/v* controller or route. That includes `/wc/v[123]/orders/{id}/refunds` and `/wc/v4/refunds`, which are lane-gated (OQ2).
- WP Admin screens and order actions (Q9).
- Sales_Scope / #631.
- `/payments/{uuid}/void` and every other payments route except `refund`. A payment void is not the void capability (Q13).
- The Pro repo.

## Tests

Every test is named `test_[feature]_[scenario]_[expected_result]`, follows Arrange / Act / Assert, and uses `assertSame( expected, actual )`.
- T1–T8 and T13–T26 live in `Test_Rest_Dispatch_Sale_Actions` and run on both storages through the `_HPOS` subclass.
- T9–T12 and T27 live in `Test_Refund_Permission`, with the `storage_modes` provider. T9 sits there because it is a payments route.
- In every "with capability" test, assert the precondition `assertTrue( current_user_can( <cap> ) )` first. If the test user lacks it on base, grant it in setUp with `add_cap( <cap>, true )` and say so in the report.
- For a refused push, read the mutation's error the way the selling test reads a failed mutation. Assert the code, `403` and the message. Then assert that `order_revision( $id )` is unchanged and that the order's status and item count are unchanged.

| # | Name | Arrange → Act | Assert |
|---|---|---|---|
| T1 | `test_void_cancel_open_sale_with_items_without_capability_returns_403` | `make_order('pos-open',1)`, `deny(VOID)`; update `status=cancelled` | 403 `wcpos_void_not_permitted`; status `pos-open`; revision unchanged |
| T2 | `test_void_cancel_open_sale_with_capability_cancels` | as T1, no deny | mutation ok; status `cancelled` |
| T3 | `test_void_delete_open_sale_with_items_without_capability_returns_403` | `make_order('pos-open',1)`, `deny(VOID)`; DELETE | 403 `wcpos_void_not_permitted`; `wc_get_order($id)` still `pos-open` (not `trash`) |
| T4 | `test_void_delete_empty_cart_without_capability_deletes` | `pos-open` order with no items and no money, `deny(VOID)`; DELETE | mutation ok; order trashed or gone, matching base behaviour for the same delete |
| T5 | `test_void_cancel_empty_cart_without_capability_cancels` | empty `pos-open` order, `deny(VOID)`; update `status=cancelled`, no lines | mutation ok; status `cancelled` |
| T6 | `test_void_cancel_with_order_status_capability_only_returns_403` | `make_order('pos-open',1)`, `deny(VOID)`, ORDER_STATUS kept; update `cancelled` | 403 `wcpos_void_not_permitted` |
| T7 | `test_void_cancel_split_sale_without_refund_capability_returns_403` | order with total > 10, `record_cash($id,'5.00')` → `pos-partial`; `deny(REFUND)`; update `cancelled` | 403 `wcpos_refund_not_permitted`; ledger rows (`Ledger::instance()->read`) unchanged; status `pos-partial` |
| T8 | `test_void_cancel_split_sale_with_both_capabilities_passes_guard` | as T7 without deny. Also run the same push once with a `current_user_can` filter forcing every capability on (the guard short-circuits), and record that answer | the two answers have the same code/status. Proves the guard adds nothing when both are held. If the base answer is itself an error, the test asserts that code |
| T9 | `test_payment_void_pending_leg_without_void_capability_returns_200` | split: captured cash leg plus a pending leg seeded as in `test_void_captured_cash_leg_mid_split_returns_200_voided`; `deny(VOID)`; POST `…/payments/{pending uuid}/void` | 200; row voided |
| T10 | `test_refund_allocate_without_capability_returns_403` | as `test_refund_of_that_row_is_allowed` (paid row, `wc_create_refund(... 'refund_payment'=>false)`); `deny(REFUND)`; POST `…/payments/{uuid}/refund` | 403 `wcpos_refund_not_permitted`; ledger read before equals after; re-posting the same `command_id` with the capability restored is not answered from a stored entry (it runs: 200) |
| T11 | `test_refund_allocate_with_capability_returns_200` | as T10, no deny | 200 (same assertions as the existing allowed test) |
| T12 | `test_refund_then_reprint_without_refund_capability_returns_200` | T11's arrange and act; then `deny(REFUND)`; GET `/wcpos/v1/receipts/{id}` | 200 |
| T13 | `test_void_cancel_after_payment_void_without_capability_returns_403` | T9's order after the leg void (captured leg remains); `deny(VOID)`; update `cancelled` | 403 `wcpos_void_not_permitted` (VOID is checked before REFUND) |
| T14 | `test_order_status_create_pos_open_without_capability_creates` | `deny(ORDER_STATUS)`, `deny(REOPEN)`; create with `status=pos-open` and one line | mutation ok; order exists, `pos-open` |
| T15 | `test_order_status_unpark_pending_to_pos_open_without_capabilities_applies` | `make_order('pending',1)`; `deny(ORDER_STATUS)`, `deny(REOPEN)`; update `pos-open` | mutation ok; status `pos-open` |
| T16 | `test_order_status_open_to_on_hold_without_capability_returns_403` | `make_order('pos-open',1)`, `deny(ORDER_STATUS)`; update `on-hold` | 403 `wcpos_order_status_not_permitted`; status `pos-open` |
| T17 | `test_order_status_open_to_pending_without_capability_returns_403` | as T16 with `pending` | 403 `wcpos_order_status_not_permitted` |
| T18 | `test_order_status_create_on_hold_without_capability_returns_403` | `deny(ORDER_STATUS)`; create with `on-hold` and one line, fresh uuid | 403 `wcpos_order_status_not_permitted`; no order with that uuid (`resolve` by uuid meta finds none) |
| T19 | `test_order_status_echoed_status_with_line_change_without_capability_applies` | `make_order('pos-open',1)`, `deny(ORDER_STATUS)`; update `status=pos-open`, quantity 2 | mutation ok; quantity 2 |
| T20 | `test_reopen_completed_sale_without_capability_returns_403` | completed sale (paid through `record_cash` for the full total, then `completed`); `deny(REOPEN)`; update `pos-open` | 403 `wcpos_reopen_not_permitted`; status `completed` |
| T21 | `test_reopen_completed_sale_with_capability_reopens` | as T20, no deny | mutation ok; status `pos-open` |
| T22 | `test_reopen_with_line_edit_without_capability_returns_403_not_422` | as T20; update `pos-open` and quantity +1 | 403 `wcpos_reopen_not_permitted` (`assertNotSame('reopen_required', code)`); quantity unchanged |
| T23 | `test_reopen_completed_to_pending_with_order_status_only_returns_403` | as T20, ORDER_STATUS kept; update `pending` | 403 `wcpos_reopen_not_permitted` |
| T24 | `test_void_cancel_completed_sale_without_refund_capability_returns_403` | as T20's sale; VOID kept, `deny(REFUND)`; update `cancelled` | 403 `wcpos_refund_not_permitted` |
| T25 | `test_void_stale_cancel_without_capability_returns_409` | `make_order('pos-open',1)`, `deny(VOID)`; update `cancelled` with a wrong `baseRevision` | 409 `woo_rxdb_sync_conflict` |
| T26 | `test_void_stale_delete_without_capability_returns_409` | as T3 with a wrong `baseRevision` | 409 `woo_rxdb_sync_conflict` |
| T27 | `test_refund_allocate_stale_without_capability_returns_409` | T10's arrange; envelope `revision` overridden with `'sha256:stale'` | 409 `wcpos_revision_stale` |

Notes:
- If the existing path refuses T7 or T24's push for money reasons when the guard is switched off (for example `wcpos_money_in_motion`), the 403 must still come first. That ordering is what those tests prove.
- T20's completed sale: use whatever the existing reopen tests on base use to build a completed, paid sale. Grep `reopens\|reopen_required` under `tests/includes/Sync` and reuse that arrange. Name the test you copied it from in your report.

## Mutations

Apply each one alone, run the named test, record the failing output, then revert. The worktree is never left with a mutation in it.

| # | Mutation | Must fail |
|---|---|---|
| M1 | Empty-cart helper always returns false | T4, T5 |
| M2 | Empty-cart helper ignores stored items (only the forward lines) | T3 |
| M3 | Reopen uses "target is `pos-open` and stored is not `pos-open`" (the `enters_pos_cart` rule) instead of `reopens()` | T15 |
| M4 | Order-status step skips `on-hold` | T16 |
| M5 | `judge_push` call moved after `money_gate` in `prepare_order_update_after_read` | T22 |
| M6 | `refund_refusal` call removed from `refund_item` | T10 |
| M7 | OQ1: the `has_money()` → REFUND branch removed | T7, T24 |
| M8 | Classification checks ORDER_STATUS before VOID for `cancelled` | T6 |
| M9 | `judge_delete` call removed from `delete` | T3 |
| M10 | `judge_push` call removed from `prepare_create` | T18 |
| M11 | `refund_refusal` returns null when the user lacks the cap but `$order->is_paid()` | T10 |
| M12 | The guard checks `current_user_can( self::VOID )` for the payment void route (add a call in `void_item`) | T9 |

## Budget

- Estimate: about 230 added production lines. The guard is about 170 with docblocks, `Order_Writer` about 40, `Payments_Controller` about 12.
- Cap: **600** added production lines. Stop and report if you exceed it.
- Tests are uncapped: two sync test files of about 450 lines between them, plus the refund test file of about 250.

## Acceptance

Run every PHPUnit test through the slot, filtered, never the whole suite. Use a Bash timeout of 660000:

```
TEST_SLOT_PRIORITY=1 ~/.claude/bin/test-slot-run --wait 600 /Users/claude/.claude/jobs/6aeb525c/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist <file> [--filter <X>]
```

1. `tests/includes/Sync/Test_Rest_Dispatch_Sale_Actions.php`: all tests (posts).
2. `tests/includes/Sync/Test_Rest_Dispatch_Sale_Actions_HPOS.php`: all tests (HPOS).
3. `tests/includes/API/V2/Test_Refund_Permission.php`: all tests (both storage modes through the provider).
4. Neighbours still pass, one run each:
   - `tests/includes/Sync/Test_Rest_Dispatch_Selling_Permissions.php`;
   - `tests/includes/API/V2/Test_Payments_Controller.php`;
   - `tests/includes/API/V2/Test_Refund_Session_Binding.php`;
   - every file under `tests/includes/Sync` or `tests/includes/API/V2` whose name matches `Reopen|Order_Writer|Void`. List them with `ls` first, and pass `--test-suffix .php` if you give a directory.
5. Check that the `Tests:` count of every run is non-zero.
6. Run `vendor/bin/phpcs` on the three changed production files and the new test files, inside tests-cli.
7. Run phpstan on the changed production files, single process (`--debug`), if the repo config allows.
8. Record each test first failing, then passing, per impl-common.
9. Record each mutation's failing output (§Mutations).
10. At the end: `wp-env destroy --force` in your worktree.

## Stop rule

Stop and report, without working around it, if:
- the cap is exceeded;
- a neighbour test fails and the fix would touch an out-of-scope file;
- `Sale_State::reopens()`, `open()` or `has_money()` does not behave as §Classification assumes for T15, T20 or T7's arrange;
- the stale check is not before `context_factory()` / `delete()` on your base;
- a test needs a change to `Write_Controller`;
- you reach the three-hour limit.

Report the partial state and the exact failing command.

## Do not

- Do not use `enters_pos_cart()`, and do not port it from `main`.
- Do not return a `refused[]` entry or HTTP 200 for any of the four (Q3).
- Do not touch `/payments/{uuid}/void` (Q13), WP Admin (Q9), v1, or wc/v*.
- Do not add a hook, a filter, an option, meta or a table. Do not add a `woocommerce_pos_*` hook.
- Do not rename a code. Do not write a message outside the "You are not allowed to …" form.
- Do not log, note or write anything on a refusal.
- Do not change what `money_gate`, `judge_coupons` or `in_motion` decide; only reuse `$state`.
- Do not push, open a PR or comment.

## Pro handoff

This is for the Pro worker, not this branch.
- Pro's refund routes (the ones that create a WooCommerce refund and call `Ledger::refund( …, null )` or `wc_create_refund`) call `\WCPOS\WooCommercePOS\Services\Sale_Action_Guard::refund_refusal( $order )` after they resolve the order and check edit access, and before any write. They return the `WP_Error` as is.
- No filter or hook changes. `refund_refusal()` is public API from this release: its signature changes only under the deprecation rule in the repo's CLAUDE.md.
- The lane gate PR can treat `refund_woocommerce_pos_sales` as enforced on the v2 money route and on Pro's routes. It still owns `/wc/v[123]/orders/{id}/refunds` and `/wc/v4/refunds` under a WCPOS token (OQ2).

## Open questions (each has a default; build the default)

- **OQ1. Does cancelling or deleting a sale that has money need REFUND as well as VOID?** This covers a split payment between legs, and a paid or completed sale.
  - Q11 defines a void as `open() && ! has_money()`, so a cancel with money is more than a void: money goes back.
  - **Default:** it needs VOID and REFUND, checked in that order.
  - Alternative: VOID alone. That drops M7, T7 and T24, and changes 2a and 6e.
- **OQ2. Should Free also guard refund creation on wc/v*?** The brief names `wcpos/v2/orders/{id}/refunds` create, but no such route exists on `next` or `main`.
  - The v2 refunds collection is a read-only proxy (`includes/Sync/Collections.php` L342–356, `write => null`).
  - Refunds are created on `/wc/v[123]/orders/{id}/refunds`, on `/wc/v4/refunds`, and on Pro's routes.
  - **Default:** no wc/v* guard in this slice. The brief drops the v1/wc-v3 token guard because those routes are lane-gated, and Pro's routes are covered by `refund_refusal()`.
  - Check for the lane gate PR: does it cover `/wc/v4/refunds`, or only v1 to v3? If only v1 to v3, it should add the v4 pattern (one regex). Do not add it here.

## Rulings on the open questions (worker, 8 Dec 20:05)

- OQ1: yes. Cancelling or deleting a sale that has money needs refund as well as void.
- OQ2: yes. Free gates `/payments/{uuid}/refund` plus the public helper `Sale_Action_Guard::refund_refusal()`. wc/v* refund creation stays with the lane gate.
