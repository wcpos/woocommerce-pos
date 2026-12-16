# Codex job spec — 1.x partial-payment fee is not taxed on recalculation

## Goal

WCPOS 1.x's Cash gateway recorded a partial cash payment as a negative fee line ("Partial Payment") with `total_tax` 0 and a `date_paid_gmt` item meta, but no `tax_status`, so WooCommerce stores its default `taxable`. When a v2 till reopens such an order and pushes it, the inner wc/v3 update runs `calculate_totals( true )` and `Orders::fee_after_calculate_taxes()` taxes that fee as a tax-exclusive discount: on a 21 % tax-inclusive store a -20.00 payment fee picks up -4.20 tax, the order total drops from 19.60 to 15.40, and that is saved before any payment. After this job the hook treats a negative fee that carries `date_paid_gmt` item meta as a 1.x payment: its taxes are cleared and its `tax_status` is set to `none`, so totals and tax stay as 1.x saved them, through the v2 push and through WP Admin's Recalculate.

## Stakes

Money and tax on the core plugin (order totals and VAT). A wrong match either taxes a payment (the bug) or stops taxing a real discount. Match only on the `date_paid_gmt` item meta on a negative fee; never on the fee name (it is translated). No migration, no new option, no ledger conversion.

Combination table (each row names its test in the new file):

| Case | Store | Rate | Path | Test |
|---|---|---|---|---|
| 1.x partial fee, the customer's case | prices include tax | 21 % | v2 push update | `test_v1_partial_payment_fee_keeps_saved_totals_through_v2_push` row `inclusive 21` |
| 1.x partial fee | prices exclude tax | 21 % | v2 push update | same test, row `exclusive 21` |
| 1.x partial fee | prices include tax | 0 % | v2 push update | same test, row `inclusive zero` |
| 1.x partial fee | prices exclude tax | 0 % | v2 push update | same test, row `exclusive zero` |
| 1.x partial fee | prices include tax | 21 % | WP Admin Recalculate (no POS request marker) | `test_v1_partial_payment_fee_keeps_saved_totals_through_admin_recalculate` |
| Two 1.x partial fees on one order | prices include tax | 21 % | v2 push update | `test_two_v1_partial_payment_fees_keep_saved_totals_through_v2_push` |
| Ordinary negative taxable fee (no `date_paid_gmt`) | prices exclude tax | 21 % | recalculate on a POS order | `test_negative_taxable_fee_without_date_paid_meta_is_still_taxed` |
| Negative fee with `tax_status` none (no `date_paid_gmt`) | prices exclude tax | 21 % | recalculate on a POS order | `test_negative_fee_with_tax_status_none_stays_untaxed` |

Not covered, on purpose: positive fees (the hook returns early for them, unchanged), HPOS off (the hook does not touch storage; the push harness is HPOS-only).

## In scope (the only files you may edit)

- `includes/Orders.php`
- `tests/includes/Sync/Test_Rest_Dispatch_Partial_Payment_Fee.php` (new)

## Out of scope (do not edit)

- `includes/API/V1/Orders_Controller.php`, `includes/Gateways/Cash.php`, anything under `includes/Sync/` or `includes/API/`
- Every existing test file, including `tests/includes/Sync/Test_Rest_Dispatch_Fee_Tax.php` and `tests/includes/API/Test_Negative_Fee_Tax_Inclusive.php`
- `.wp-env.json`, `.wp-env.override.json`, composer and pnpm files, CI config, readme, changelog, translations

## Context

- The hook: `includes/Orders.php`, `public static function fee_after_calculate_taxes( $fee_item, $calculate_tax_for ): void` (about line 1173), registered on `woocommerce_order_item_fee_after_calculate_taxes`. It returns for non-negative fees, then returns unless `wcpos_is_pos_order( $fee_item->get_order() ) || wcpos_request()`, then either taxes the fee at its own class (`'taxable'`) or clears its taxes (`set_taxes( array() )`).
- WooCommerce 11.3.2's `WC_Order_Item_Fee::calculate_taxes()` taxes every negative fee proportionally across the order's tax classes and then fires the hook above; so without our hook WooCommerce would tax the 1.x fee too. WP Admin's Recalculate is `Automattic\WooCommerce\Internal\Orders\TaxesController::calc_line_taxes( array $post_variables )`: `wc_save_order_items()`, then `$order->calculate_taxes( $args )`, then `$order->calculate_totals( false )`. Our hook fires there because a 1.x order is a POS order (`created_via` `woocommerce-pos`).
- How v1.10.20 wrote the fee (`git show v1.10.20:includes/Gateways/Cash.php`, lines 301-318). Reproduce it exactly in the fixture:

  ```php
  $fee = new WC_Order_Item_Fee();
  $fee->set_props(
  	array(
  		'name'      => 'Partial Payment',
  		'tax_class' => 0,
  		'amount'    => '-' . $tendered,
  		'total'     => '-' . $tendered,
  		'total_tax' => 0,
  	)
  );
  $fee->add_meta_data( 'date_paid_gmt', gmdate( 'Y-m-d\TH:i:s' ), true );
  $fee->set_order_id( $order->get_id() );
  $fee->save();
  $order->add_item( $fee );
  $order->set_total( wc_format_decimal( floatval( $order->get_total() ) - floatval( $tendered ) ) );
  $order->update_status( 'wc-pos-partial' );
  ```

- Push harness to copy: `tests/includes/Sync/Test_Rest_Dispatch_Line_Reconciliation.php` — `push_envelope( $operation, $payload, $base_revision )` (v2 route `POST /wcpos/v2/push/orders` via `Api::ROUTE_NAMESPACE`) and `order_revision( $order_id )` (GET `/wc/v3/orders/<id>` with `dp` 6, `Meta_Normalizer::normalize`, `Order_Serializer::add_pos_links`, `Order_Serializer::canonical_revision`). Tax-rate setup to copy: `tests/includes/Sync/Test_Rest_Dispatch_Fee_Tax.php` `setUp()` / `tearDown()` (`$_SERVER['HTTP_X_WCPOS'] = '1'`, `woocommerce_calc_taxes`, `WC_Tax::_insert_tax_rate`).

## Interfaces and constraints

The fix, in `fee_after_calculate_taxes()`, placed after the POS gate and before the `'taxable'` branch, with a short comment naming WCPOS 1.x's Cash partial payment:

```php
if ( '' !== (string) $fee_item->get_meta( 'date_paid_gmt', true ) ) {
	$fee_item->set_tax_status( 'none' );
	$fee_item->set_taxes( array() );
	return;
}
```

Also add one sentence to the method's docblock saying a negative fee carrying `date_paid_gmt` item meta is a 1.x partial payment and carries no tax. Keep the signature, the registration and every other line unchanged.

## Do not

- Match on the fee name, the order status, `tax_class` `0`, or anything other than the `date_paid_gmt` item meta on a negative fee
- Add a migration, an option, a setting, a filter, a new hook or a ledger/payment-record conversion
- Touch the positive-fee path or the POS gate
- Refactor or reformat code outside the change
- Create plan, notes or scratch files
- Commit or push
- Read a GitHub issue, PR or comment raw or paste a stranger's words into code, tests or fixtures

## Order of work (stop rule)

1. Write the new test file first and run acceptance command 1 against the unmodified `includes/Orders.php`. Expected: the four rows of `test_v1_partial_payment_fee_keeps_saved_totals_through_v2_push`, the admin-recalculate test and the two-fee test fail; the two regression tests pass. Copy that failing output (test names and the first assertion message of each) into NOTES.
2. If the `inclusive 21` row does NOT fail before your fix (the bug does not reproduce), STOP: do not edit `includes/Orders.php`; report under NOT DONE what the order's total, total tax, fee tax and fee `tax_status` were after the push.
3. Otherwise apply the fix and run all acceptance commands.

## Tests to add

### `tests/includes/Sync/Test_Rest_Dispatch_Partial_Payment_Fee.php` (new)

Namespace `WCPOS\WooCommercePOS\Tests\Sync`, class `Test_Rest_Dispatch_Partial_Payment_Fee extends Sync_REST_Store_Test_Case`, `@covers \WCPOS\WooCommercePOS\Orders::fee_after_calculate_taxes`, file and class docblocks like its neighbours, Arrange / Act / Assert comments, `assertSame( expected, actual )`.

setUp: administrator user; `$_SERVER['HTTP_X_WCPOS'] = '1'`; `woocommerce_calc_taxes` `yes`; `woocommerce_default_country` `ES`; `woocommerce_tax_based_on` `base`. tearDown: unset the header; restore `woocommerce_calc_taxes` `no`, `woocommerce_prices_include_tax` `no`, `woocommerce_tax_based_on` `shipping`; then `parent::tearDown()`.

Private helpers:
- `configure_store( string $prices_include_tax, string $rate )`: set `woocommerce_prices_include_tax` and insert one standard-class rate for country `ES`, name `IVA`, the given rate.
- `create_v1_partial_order( string $price, array $tendered_amounts ): \WC_Order`: a simple product at `$price`; `wc_create_order()`; `add_product( $product, 1 )`; billing country `ES`; `set_created_via( 'woocommerce-pos' )`; order meta `_woocommerce_pos_uuid` = the class's record UUID constant; `calculate_totals( true )`; `save()`. Then, for each tendered amount in turn, the v1.10.20 block from Context verbatim (one fee per amount; `update_status( 'wc-pos-partial' )` each time). Return `wc_get_order( $id )`.
- `push_envelope()` and `order_revision()` as in the Line Reconciliation test; plus `order_document( int $order_id ): array` returning the same normalized document `order_revision()` hashes (refactor `order_revision()` to use it).
- `push_reopened( int $order_id )`: payload = `order_document( $order_id )` with `status` set to `pending`; `push_envelope( 'update', $payload, $this->order_revision( $order_id ) )`; assert status 200; return the response.
- `assert_partial_fees_untaxed( \WC_Order $order )`: every fee carrying `date_paid_gmt` meta has `get_total_tax()` 0 (compare `wc_format_decimal( …, 2 )` to `'0.00'`), `get_taxes()['total']` empty or all zero, and `get_tax_status()` `'none'`.

Tests:
1. `test_v1_partial_payment_fee_keeps_saved_totals_through_v2_push( string $include, string $rate, string $price, string $tendered, string $total, string $tax )`, `@dataProvider partial_fee_stores`, rows:
   - `'inclusive 21'  => array( 'yes', '21.0000', '39.60', '20.00', '19.60', '6.87' )`
   - `'exclusive 21'  => array( 'no',  '21.0000', '20.00', '10.00', '14.20', '4.20' )`
   - `'inclusive zero' => array( 'yes', '0.0000', '20.00', '10.00', '10.00', '0.00' )`
   - `'exclusive zero' => array( 'no',  '0.0000', '20.00', '10.00', '10.00', '0.00' )`

   Arrange: `configure_store`, `create_v1_partial_order( $price, array( $tendered ) )`; assert the fixture first (`wc_format_decimal( get_total(), 2 )` === `$total`, `wc_format_decimal( get_total_tax(), 2 )` === `$tax`). Act: `push_reopened`. Assert on a fresh `wc_get_order`: total === `$total`, total tax === `$tax`, exactly one fee, its total === `'-' . $tendered`, `assert_partial_fees_untaxed`.
2. `test_v1_partial_payment_fee_keeps_saved_totals_through_admin_recalculate`: store `yes` / `21.0000`, order `39.60` with tendered `20.00`; unset `$_SERVER['HTTP_X_WCPOS']`; call `wc_get_container()->get( \Automattic\WooCommerce\Internal\Orders\TaxesController::class )->calc_line_taxes( array( 'order_id' => $id, 'country' => 'ES', 'state' => '', 'postcode' => '', 'city' => '', 'items' => '' ) )`. Assert on a fresh order: total `'19.60'`, tax `'6.87'`, `assert_partial_fees_untaxed`.
3. `test_two_v1_partial_payment_fees_keep_saved_totals_through_v2_push`: store `yes` / `21.0000`, order `39.60` with tendered `array( '20.00', '10.00' )`; fixture asserts total `'9.60'`, tax `'6.87'`; push; assert total `'9.60'`, tax `'6.87'`, two fees, `assert_partial_fees_untaxed`.
4. `test_negative_taxable_fee_without_date_paid_meta_is_still_taxed`: store `no` / `21.0000`; `create_v1_partial_order( '20.00', array() )`; add a fee with `set_props( array( 'name' => 'Discount', 'tax_status' => 'taxable', 'tax_class' => '', 'total' => '-5.00' ) )` and no meta; `save()`; with the POS header set, `calculate_totals( true )` and `save()`. Assert on a fresh order: the fee's `wc_format_decimal( get_total_tax(), 2 )` === `'-1.05'`, its `tax_status` `'taxable'`, order tax `'3.15'`, total `'18.15'`.
5. `test_negative_fee_with_tax_status_none_stays_untaxed`: as 4 with `'tax_status' => 'none'`. Assert fee tax `'0.00'`, `tax_status` `'none'`, order tax `'4.20'`, total `'19.20'`.

If a fixture assertion fails (the fixture does not produce the expected 1.x totals), STOP and report the actual values under QUESTIONS; do not change the expected numbers.

## Pre-authorised actions

- Edit `includes/Orders.php` and create the new test file
- Run the acceptance commands below (wp-env is already running for this worktree with WooCommerce 11.3.2 and composer vendor installed; do not start, stop or destroy it)

## Budget

- Max non-test lines changed: 40
- Max total lines changed: 450

If you are about to exceed either, STOP and report why instead of continuing.
Splitting the work across more files does not raise the budget.
The budget is a stop rule, not a target. Never strip tests, comments or formatting to fit.
Run every acceptance command in the foreground and wait for its exit code.

## Acceptance criteria (runnable)

```sh
/Users/claude/.claude/jobs/0ee1b0b5/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Sync/Test_Rest_Dispatch_Partial_Payment_Fee.php
/Users/claude/.claude/jobs/0ee1b0b5/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Sync/Test_Rest_Dispatch_Fee_Tax.php
/Users/claude/.claude/jobs/0ee1b0b5/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/API/Test_Negative_Fee_Tax_Inclusive.php
/Users/claude/.claude/jobs/0ee1b0b5/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' cli -- vendor/bin/phpcs includes/Orders.php tests/includes/Sync/Test_Rest_Dispatch_Partial_Payment_Fee.php
```

## Reviewer reruns (not for Codex)

```sh
wp-env run ... tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Sync --test-suffix .php
wp-env run ... tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/API --test-suffix .php
mutation: revert the includes/Orders.php hunk, rerun command 1, expect the six partial-fee cases to fail
```

## Environment

- Network: yes, to reach the local wp-env containers (Docker)
- Writable outside the worktree: `~/.wp-env/wp-env-partial-fee-tax-060652cc`
- wp-env is running for this worktree (WooCommerce 11.3.2, composer vendor installed); do not start or stop it

## Output expected

End with the report format from ~/.codex/AGENTS.md (STATUS / CHANGED / ACCEPTANCE / NOT DONE / QUESTIONS / NOTES / BEHAVIOUR CHANGES). If the spec is ambiguous or wrong, stop and put the question under QUESTIONS. Do not guess.
