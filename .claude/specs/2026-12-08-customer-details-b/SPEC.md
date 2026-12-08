## Spec B: `feat(orders): fill withheld billing/shipping from the customer and resolve the receipt email recipient (roadmap#633)`

### Refs
As in Spec A. MAP §3, §4. CONTRACT §2, §3.

### Goal
1. **Fill.** A sale saved by a user without `view_woocommerce_pos_customer_details`, on a WCPOS lane, gets the customer's withheld billing and shipping keys filled from the customer record. This applies on create and on a `customer_id` change. If the order moves to a guest, those keys are cleared. Keys the cashier typed (non-empty) win.
2. **Email.** `POST /wcpos/v{1,2}/orders/{id}/email` accepts a request without `email`. The store then sends to the order billing email, else to the customer record email, else returns an error. When the store resolved the recipient, the order note names no address.

### Stakes
High: customer data and the REST contract (additive). One-way door, `needs-paul`.

### In scope
- `includes/Services/Customer_Details_Guard.php` (new; the fill)
- `includes/Init.php` (one entry, beside `Stock_Edit_Guard` at :339-354)
- `includes/API/V1/Orders_Controller.php` (the email route args at :295-300, `wcpos_send_email` at :629-668, `wcpos_recipient_email_address` at :684)
- `tests/includes/Services/Test_Customer_Details_Guard.php` (new)
- `tests/includes/Services/Test_Customer_Details_Guard_HPOS.php` (new)
- `tests/includes/API/Test_V2_Order_Email_Controller.php` (add tests only)

### Out of scope
- `Withheld_Fields` (Spec A).
- `Order_Writer` and `Order_Write_Payload`: the frozen path and `clear_email` are covered by Spec A's empty drop. Customer change on a frozen paid order stays as `money_gate` rules it today.
- `Order_Email_Controller.php`: it inherits the v1 handler.
- #2760 and #2762: do not build on them.

### Interfaces and constraints
- `Customer_Details_Guard::filter_object( $order, $request, $creating )` on `woocommerce_rest_pre_insert_shop_order_object`, priority 5, 3 args.
  - The gate copies `Stock_Edit_Guard::filter_object`:
    - return `$order` unchanged unless it is a `WC_Order`, `$request` is a `WP_REST_Request`, and the user lacks the cap;
    - and also unless `Withheld_Fields::applies_to( $request ) || Store_Scope::is_v2_lane()` holds.
  - It acts only when `$creating` is true or `customer_id` is in `$order->get_changes()`.
  - For each of `billing` and `shipping`, and each key in `email`, `phone`, `company`, `address_1`, `address_2`:
    - skip a key the order has no setter for (`set_shipping_email` does not exist);
    - skip a key the request posted as a non-empty string (`$request['billing']['email']`);
    - otherwise set it from `WC_Customer( customer_id )`'s getter, or to `''` when `customer_id` is 0.
  - On create with `customer_id` 0, do nothing: a guest sale keeps what was typed.
  - Never call `save()`, because this runs inside the REST insert.
- The key list is one constant in the guard, with a comment that it must equal `Withheld_Fields` `CUSTOMER_DETAIL_KEYS`. When A and B both land, a follow-up may make the guard read A's constant. Do not reach into A's file in this spec.
- Register in `Init.php` with the same `reason`/`phase: post-latch` style: "At 5, before WC computes totals; fills withheld billing and shipping from the customer record for a user without view_woocommerce_pos_customer_details. Unconditional: wc/v3 under a WCPOS token carries no marker."
- **Email route:**
  - `email` becomes `'required' => false`. Keep `format: email`, so an empty string still returns 400 `rest_invalid_param`.
  - In `wcpos_send_email`, resolve `$recipient`:
    - the trimmed `$request['email']` when given;
    - else `$order->get_billing_email()`;
    - else, if `$order->get_customer_id() > 0`, `( new WC_Customer( id ) )->get_email()`.
  - If none, return `new WP_Error( 'wcpos_order_email_no_recipient', __( 'This order has no email address to send to.', 'woocommerce-pos' ), array( 'status' => 422 ) )` before any note or send.
  - `save_to=billing` without `email` → 400 `wcpos_order_email_missing_address`. Saving needs a typed address.
  - Store the resolved recipient in a property, and have `wcpos_recipient_email_address()` return it.
  - Note text:
    - with a typed email: unchanged;
    - store-resolved: `Order details manually sent to the customer's email address from WCPOS.` (a new string, no `%s`).

### Tests (write them first and watch them fail)
In `Test_Customer_Details_Guard` (and `_HPOS` via storage arrange). The fixture is the same as Spec A's customer; copy the values, since you cannot edit the trait.
- **T1** `test_customer_details_guard_restricted_v1_create_fills_full_billing_and_shipping`: the restricted cashier, with a token, `POST /wcpos/v1/orders` with `customer_id` and only names plus country, state, postcode and city. The stored order has billing email, phone, company, address_1 and address_2, and shipping phone, company, address_1 and address_2, equal to the customer's.
- **T2** `test_customer_details_guard_restricted_v2_push_create_fills_full_billing`: the same through the v2 push (`Store_Scope` lane).
- **T3** `test_customer_details_guard_typed_value_wins_over_customer_record`: billing phone is posted `+61 499 000 000`. The stored phone is the typed one; the other keys are filled.
- **T4** `test_customer_details_guard_customer_change_refills_from_new_customer`: an existing order for customer A is updated to customer B. The billing email and address_1 are B's.
- **T5** `test_customer_details_guard_change_to_guest_clears_withheld_keys`: billing email and address_1 become `''`; first_name is kept as posted.
- **T6** `test_customer_details_guard_permitted_user_is_untouched`: a permitted cashier creates with only names, and the stored billing email is `''`.
- **T7** `test_customer_details_guard_wc_v3_cookie_is_untouched`: a cookie wc/v3 create by a restricted user is not filled, because the lane does not apply.
- **T8** `test_customer_details_guard_update_without_customer_change_does_not_refill`: the order's billing address_1 was changed by an admin. A restricted update of `customer_note` leaves the admin's value.
- **T9** `test_customer_details_guard_fill_feeds_totals_tax_location`: with tax based on billing, the stored order's tax location after create equals the customer's billing country, state, postcode and city. This guards that the fill does not move tax.

In `Test_V2_Order_Email_Controller` (capture with `pre_wp_mail`, recording `$atts['to']` and returning true):
- **T10** `test_send_email_without_address_sends_to_order_billing_email`, on v1 and v2: the recipient is the order's billing email, the response is 200 `{success:true}`, and no order note contains the address.
- **T11** `test_send_email_without_address_falls_back_to_customer_email`: the order has an empty billing email and a customer with an email.
- **T12** `test_send_email_without_address_and_no_email_returns_422`: the error code is `wcpos_order_email_no_recipient`, and nothing is sent.
- **T13** `test_send_email_with_address_keeps_existing_behaviour`: the typed recipient, and a note containing the address.
- **T14** `test_send_email_save_to_billing_without_address_returns_400`.
- **T15** `test_send_email_restricted_cashier_without_address_reaches_customer`: the cashier lacks the cap, has a token, and sends no `email`. The mail goes to the stored address, and the response body contains no `@`.

### Do not
- Do not save inside the pre-insert hook (`Save_Reentry_Guard` fails it).
- Do not read the order through `*_post_meta`.
- Do not touch `Order_Writer`. Do not add a hook. Do not change the email route's response shape.

### Pre-authorised actions, Budget
As Spec A. Non-test lines: 200 at most. Total: 900 at most. Wall clock: 3 hours.

### Acceptance criteria
```sh
W=/Users/claude/.claude/jobs/6aeb525c/tmp/wpenv/node_modules/.bin/wp-env
~/.claude/bin/test-slot-run --wait 600 $W run tests-cli --env-cwd=wp-content/plugins/<dir> vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Services/Test_Customer_Details_Guard.php
~/.claude/bin/test-slot-run --wait 600 $W run tests-cli --env-cwd=wp-content/plugins/<dir> vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Services/Test_Customer_Details_Guard_HPOS.php
~/.claude/bin/test-slot-run --wait 600 $W run tests-cli --env-cwd=wp-content/plugins/<dir> vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/API/Test_V2_Order_Email_Controller.php
~/.claude/bin/test-slot-run --wait 600 $W run tests-cli --env-cwd=wp-content/plugins/<dir> vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Services/Test_Stock_Edit_Guard.php
~/.claude/bin/test-slot-run --wait 600 $W run tests-cli --env-cwd=wp-content/plugins/<dir> vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/API/Test_Withheld_Cost_Parity.php
$W run tests-cli --env-cwd=wp-content/plugins/<dir> vendor/bin/phpcs includes/Services/Customer_Details_Guard.php includes/Init.php includes/API/V1/Orders_Controller.php tests/includes/Services/Test_Customer_Details_Guard.php
```
Each exits 0 with a non-zero `Tests:` count. Add the v2 Order_Writer tests (`tests/includes/API/V2/*Order_Writer*`) as regressions.

### Reviewer reruns (mutations)
- N1: drop the registration → T1, T2.
- N2: drop the `is_v2_lane` branch → T2.
- N3: fill unconditionally (ignore typed values) → T3.
- N4: act on create only → T4, T5.
- N5: drop the cap check → T6.
- N6: drop the `applies_to` gate → T7.
- N7: act on every update → T8.
- N8: drop the billing-email fallback → T10.
- N9: drop the customer fallback → T11.
- N10: send with an empty recipient instead of 422 → T12.
- N11: keep `%s` in the resolved note → T10.

Then run the full suite and the HPOS twins.

### Combination table (customer data path; this is the money-path rule's analogue, because tax location is involved)

| Lane | Actor | Customer | Posted withheld keys | Expected stored | Test |
|---|---|---|---|---|---|
| v1 create | restricted | named | none | filled | T1 |
| v2 push create | restricted | named | none | filled | T2 |
| v1 create | restricted | named | phone typed | phone typed, rest filled | T3 |
| update | restricted | A→B | none | B's | T4 |
| update | restricted | A→guest | none | cleared | T5 |
| create | permitted | named | none | not filled (today's behaviour) | T6 |
| wc/v3 cookie | restricted | named | none | not filled | T7 |
| update | restricted | unchanged | none | untouched | T8 |
| v2 push update | restricted | unchanged | `''` | untouched (Spec A, T6/T8) | A-T6, A-T8 |
