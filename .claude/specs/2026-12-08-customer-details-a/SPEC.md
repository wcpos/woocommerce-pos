## Spec A: `feat(permissions): withhold customer contact details through the Withheld_Fields seam (roadmap#633)`

Copied from `/Users/claude/agent/handoff/perm-633-map/SPEC-DRAFT.md` (Spec A). Base: `origin/next` 7f185cf2.

Settled by the dispatching worker (2026-12-08): withheld keys are `email`, `phone`, `company`,
`address_1` and `address_2` inside billing/shipping/billing_address/shipping_address, plus the
customer's top-level `email`. `city`, `state`, `postcode`, `country` and the names stay visible
(till tax parity). `company` is withheld. The list lives in one named constant so a front-desk
ruling can change it.

### Refs
roadmap#633; spec §10 (`/Users/claude/.claude/jobs/6aeb525c/tmp/perm/spec.md`); cost precedent roadmap#623, PRs #2811 and #2836 on next; MAP §1, §2, §5.

### Goal
For a user without `view_woocommerce_pos_customer_details`, every response the seam covers omits:
- the customer's top-level `email`;
- `email`, `phone`, `company`, `address_1` and `address_2` inside `billing`, `shipping`, `billing_address` and `shipping_address`.

The seam covers wcpos/v1, wcpos/v2, and wc/v3 under a WCPOS token. Revisions hash the same projection. A withheld key that arrives empty in a write is treated as absent. A permitted user, and a wc/v3 cookie request, see no change.

### Stakes
High: customer data. Tier `store`. One-way door (customer data, REST contract): the PR gets `needs-paul`.

### In scope (the only files you may edit or create)
- `includes/Services/Withheld_Fields.php`
- `tests/Helpers/Withheld_Fields_Walk.php` (add only: a customer fixture, `contact_paths()`, sentinel constants)
- `tests/includes/API/Test_Withheld_Customer_Details_Walk.php` (new)
- `tests/includes/API/Test_Withheld_Customer_Details_Walk_HPOS.php` (new; subclass via `arrange_storage()`, as `Test_Withheld_Fields_Walk_HPOS`)
- `tests/includes/Sync/Test_Withheld_Customer_Details_Revisions.php` (new)

### Out of scope
- `Init.php`: no new registration, because the three hooks already run `Withheld_Fields`.
- `Order_Writer`, `Order_Write_Payload`, the email route (Spec B).
- Search columns (Q3), `username` and `avatar_url` (Q2), server-rendered receipts (Q4), order notes (Q5).
- `Permission_Registry`: the row exists. The cost walk test `Test_Withheld_Fields_Walk.php` must not be edited.

### Context

| Site | Today | Change |
|---|---|---|
| `Withheld_Fields.php:24` `MAP` | key list per permission | unchanged; add scoped constants beside it |
| `:34` `withheld_for()` | flat key list | also returns scoped entries for the customer-details permission (format below) |
| `:184` `remove()` | drops a key anywhere | also drops scoped entries by parent key, and the customer top-level `email` |
| `:141` `filter_request()` | drops withheld keys from params | for scoped entries, drops only `''`/`null` values; cost entries unchanged |
| `:82` `project_for_revision()` | strips via `withheld_for` | unchanged (inherits) |

### Interfaces and constraints
- **Constants:**
  - `ADDRESS_PARENTS = array( 'billing', 'shipping', 'billing_address', 'shipping_address' )`;
  - `CUSTOMER_DETAIL_KEYS = array( 'email', 'phone', 'company', 'address_1', 'address_2' )`;
  - `CUSTOMER_DETAILS = 'view_woocommerce_pos_customer_details'`.
  - Each gets a comment naming roadmap#633 and why the location fields stay (till tax, MAP §1.4).
- **`withheld_for()`** keeps its signature and return type. When the user lacks `CUSTOMER_DETAILS` (or is user 0), it adds:
  - one entry `"<parent>.<key>"` per parent × key;
  - the entry `"billing+email"`, meaning top-level `email` in an object that also has a `billing` key.
  - Flat cost keys never contain `.` or `+`.
- **`remove()`** gains a trailing `string $parent = ''` parameter (it stays private). A key is dropped when one of these holds:
  - it is a flat withheld key (today's rule);
  - `"$parent.$key"` is withheld;
  - `$key === 'email'`, `"billing+email"` is withheld, and the current node has a `billing` key.
  - Pass the current key as `$parent` when recursing.
  - `meta_data` handling is unchanged. Scoped entries never match meta.
- **`filter_request()`**: for a scoped drop, remove the value only when it is `''` or `null`. A flat key is removed whatever its value, as today.
  - Implementation: pass a `bool $empty_only_for_scoped` flag into `remove()` from `filter_request` only.
  - Responses and revisions drop scoped keys whatever their value.
- Absent, never null. User 0 fails closed. Admin and permitted users get `$data` back identical (`strip` returns the same value when nothing was removed).
- No new hook or filter.

### Tests (write them first and watch them fail)
**Fixture** (trait, `create_contact_customer()`): a customer with:
- username `walk633`;
- email `walk633@example.test`;
- billing: `first_name` Walk, `last_name` Sixthree, `company` `Withheld633 Pty`, `address_1` `633 Withheld St`, `address_2` `Unit 633`, `city` Sydney, `state` NSW, `postcode` 2000, `country` AU, `email` `walk633@example.test`, `phone` `+61 400 633 633`;
- shipping: the same, plus `phone` `+61 400 633 634`;
- an order for that customer with the same billing and shipping, paid.

`contact_paths($body)` returns every path whose **string value contains** any sentinel: the email, both phones, `633 Withheld St`, `Unit 633` or `Withheld633`. Matching on values catches a leak under any key.

T-numbers in `Test_Withheld_Customer_Details_Walk` (and `_HPOS`):
- **T1** `test_customer_details_admin_control_sees_contact_on_customer_and_order_paths`: under a token, admin `contact_paths` is non-empty for `/wcpos/v1/customers/{id}`, `/wcpos/v1/orders/{id}`, `/wcpos/v1/receipts/{order}` (mode live), the v2 customers pull and the v2 orders pull.
- **T2** `test_customer_details_restricted_walk_serves_no_contact_on_any_get`: the full GET walk, reusing the walk machinery. Add `customers => [customer id]` to `candidates()` in the new class. `assertGreaterThan(100, count)`. Every path has `contact_paths() === array()`. Every path where admin saw contact returns 200 for the cashier.
  - Paths that print sentinels by design go in a listed `UNWALKABLE`-style const with a reason (pdf, cloudprnt and closures/export, as in the cost walk).
- **T3** `test_customer_details_restricted_customer_record_keeps_names_and_location`: on the v1 single customer, the restricted response has `billing.first_name === 'Walk'`, `billing.country === 'AU'` and `billing.postcode === '2000'`. It has no `email` key and no `billing.email`, `billing.phone`, `billing.address_1` or `billing.company`. The response still has the key `billing`.
- **T4** `test_customer_details_wc_v3_with_token_serves_no_contact` covers `/wc/v3/customers/{id}`, `/wc/v3/customers?search=Walk`, `/wc/v3/orders/{id}` and `/wc/v3/orders`. **T5** `test_customer_details_wc_v3_with_cookie_keeps_contact`.
- **T6** `test_customer_details_restricted_push_empty_billing_keeps_stored_address`: the restricted cashier pushes a v2 customer update with `billing.email ''`, `billing.phone ''` and `billing.address_1 ''`, plus `first_name` changed. Afterwards the stored `WC_Customer` keeps all three values and has the new first name.
- **T7** `test_customer_details_restricted_push_typed_values_are_stored_not_served`: the restricted cashier creates a customer by v2 push with a typed email, phone and address_1. The stored customer has all three. The push response record has none of them.
- **T8** `test_customer_details_restricted_v1_order_update_empty_billing_email_does_not_clear`: `PUT /wcpos/v1/orders/{id}` with `billing.email ''` leaves `get_billing_email() === 'walk633@example.test'`.
- **T9** `test_customer_details_permitted_cashier_sees_contact`: the role keeps the cap, so the cashier sees contact; the strip is gated on the cap, not the role.
- **T10** `test_customer_details_store_and_cashier_records_keep_email`: the `/wcpos/v1/cashier` (or auth user) payload still has the cashier's own `email` for a restricted cashier. This guards the shape rule against a global strip.

`Test_Withheld_Customer_Details_Revisions`:
- **T11** `test_customer_details_restricted_customer_revision_matches_served_record`: the revision served on the v2 customer pull equals `Revision::compute` of the served record, and differs from the admin's revision.
- **T12** `test_customer_details_restricted_order_base_revision_accepts_push`: a restricted push with `baseRevision` = the revision the cashier pulled returns 2xx, not 409.

Names follow `test_[feature]_[scenario]_[expected_result]`; assertions are `assertSame( expected, actual )`.

### Do not
- Do not add `email` (or any address key) to the flat `MAP`.
- Do not strip at build time (`Receipt_Data_Builder`, `Fiscal_Record_Store`, serializers).
- Do not edit the cost tests. Do not add a hook. Do not touch Spec B files.

### Pre-authorised actions
As in the example spec (`d53747aa:.claude/specs/2026-12-08-product-digest-scope-filter/SPEC.md`):
- the standalone wp-env `/Users/claude/.claude/jobs/6aeb525c/tmp/wpenv/node_modules/.bin/wp-env`;
- `.wp-env.override.json` set to `{"plugins": ["https://downloads.wordpress.org/plugin/woocommerce.11.3.1.zip", "."]}`;
- composer install inside the container only;
- one commit with the Co-Authored-By and Claude-Session trailers;
- `wp-env destroy --force` at the end.

### Budget
Non-test lines: 120 at most. Total: 900 at most. Wall clock: 3 hours.

### Acceptance criteria (runnable, from the worktree root)
```sh
W=/Users/claude/.claude/jobs/6aeb525c/tmp/wpenv/node_modules/.bin/wp-env
~/.claude/bin/test-slot-run --wait 600 $W run tests-cli --env-cwd=wp-content/plugins/<dir> vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/API/Test_Withheld_Customer_Details_Walk.php
~/.claude/bin/test-slot-run --wait 600 $W run tests-cli --env-cwd=wp-content/plugins/<dir> vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/API/Test_Withheld_Customer_Details_Walk_HPOS.php
~/.claude/bin/test-slot-run --wait 600 $W run tests-cli --env-cwd=wp-content/plugins/<dir> vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Sync/Test_Withheld_Customer_Details_Revisions.php
~/.claude/bin/test-slot-run --wait 600 $W run tests-cli --env-cwd=wp-content/plugins/<dir> vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/API/Test_Withheld_Fields_Walk.php
~/.claude/bin/test-slot-run --wait 600 $W run tests-cli --env-cwd=wp-content/plugins/<dir> vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/API/Test_Withheld_Cost_Parity.php
~/.claude/bin/test-slot-run --wait 600 $W run tests-cli --env-cwd=wp-content/plugins/<dir> vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Sync/Test_Withheld_Cost_Revisions.php
~/.claude/bin/test-slot-run --wait 600 $W run tests-cli --env-cwd=wp-content/plugins/<dir> vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/API/Test_Customers_Controller.php
$W run tests-cli --env-cwd=wp-content/plugins/<dir> vendor/bin/phpcs includes/Services/Withheld_Fields.php tests/Helpers/Withheld_Fields_Walk.php tests/includes/API/Test_Withheld_Customer_Details_Walk.php tests/includes/Sync/Test_Withheld_Customer_Details_Revisions.php
```
Each must exit 0 with a non-zero `Tests:` count. The cost tests are regressions and must stay green unchanged.

### Reviewer reruns (mutations; each applied alone must fail the named test)
- M1: drop the `"$parent.$key"` check → T2, T3, T4.
- M2: drop the `billing+email` sibling rule → T2, T3.
- M3: make the sibling rule unconditional (any top-level `email`) → T10.
- M4: drop the empty-only branch, so typed values are dropped too → T7.
- M5: drop the scoped check from `filter_request` → T6, T8.
- M6: gate on role instead of cap → T9.
- M7: bypass `project_for_revision` for scoped keys → T11 or T12.
- M8: apply the strip on cookie wc/v3 → T5.
- After all mutations, run the full suite `pnpm run test:unit:php` plus the HPOS twins.

### Environment
Network: yes (the wp-env image and the WC zip). No wp-env is running for the worktree.

### Output expected
One commit. Report the test counts per acceptance command, the files touched, and the line counts. Stop and report if T2's path count falls below 100, or if a GET path must be listed as unwalkable for a reason other than "prints by design".

---

