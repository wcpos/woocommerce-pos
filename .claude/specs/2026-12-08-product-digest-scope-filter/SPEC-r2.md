# Spec round 2: product digest scope filter (#2926, PR #2976)

Base: branch `feat/product-digest-scope-filter` at `a669095df1bdbab4ceb90c753d8d8bd2ed53f0f2`.
Source: the independent re-derive at `/Users/claude/agent/handoff/pos-2976-rederive/VERDICT.md`, findings F1–F5. Read it first.

The code is correct and stays as it is. This round changes only the hook's docblock and two test files.

## In scope (files)

1. `includes/Sync/Digest_Index.php`: the docblock of `wcpos_product_digest_scope_sql` inside `product_scope_sql()`. Change the comment text only. Not one executable line changes.
2. `tests/includes/Sync/Test_Product_Digest_Scope.php`: one new test (F3).
3. `tests/includes/API/V2/Test_Catalog_Proxy_Products_Fast_Path.php`: tighten `test_fast_path_excludes_products_outside_the_digest_scope` (F4).

## Out of scope

- Any other file.
- Any executable change in `includes/`.
- The filter name and its arguments: keep `apply_filters( 'wcpos_product_digest_scope_sql', '', $id_expr )`. Do not add a third argument.
- `@since 2.0.10`, which stays.
- F6 (sequence-log lane).
- CHANGELOG and readme.

## Changes

### F1: docblock is store-aware

Add the following guidance to the docblock:
- The predicate must select exactly the rows the hydrated products and variations pull serves for the request being answered. A predicate that differs from the pull makes the till prune and re-pull rows on every reconcile.
- On a multi-store site (Pro), the request's store is `\WCPOS\WooCommercePOS\Sync\Store_Scope::current()`, which is null when the request names no store. The predicate may differ per store, and the scan cache is keyed on the predicate string.

Rewrite the WPML example accordingly:
- Resolve the language from the store, through a clearly named placeholder for the extension's own store→language mapping, e.g. `my_store_language( Store_Scope::current() )`.
- Fall back to `apply_filters( 'wpml_default_language', null )` when that returns null.
- Do not hard-code the site default as the only source.

### F2: docblock is NULL-safe

- Replace the `NOT IN (SELECT …)` guidance and example with a `NOT EXISTS (SELECT 1 FROM … WHERE <col> = {$id_expr} AND …)` form.
- Add one sentence warning that a `NOT IN` subquery yielding a single NULL puts every product out of scope and empties the till's catalog.
- Keep the existing guidance that ids with no row in the extension's table, including deleted ids, stay in scope.

### F5: docblock covers variations of excluded parents

- Add one sentence: a variation whose parent product is excluded must be excluded too, even when the variation has no row of its own in the extension's table.
- The example covers it, for instance by also testing `post_parent` through a `NOT EXISTS` against `{$wpdb->posts}`. Keep the example valid MySQL, and keep the existing compose rule: `'' === $scope ? $clause : "({$scope}) AND {$clause}"`.

### F3: test for an excluded row with no stored digest

Add `test_digest_scope_drift_skips_excluded_ids_with_no_stored_digest` to `Test_Product_Digest_Scope`.
- Arrange: with the callback on, the excluded translation's stored digest row is deleted from the digest table, so it is the WCML direct-insert case.
- Act: run the drill-down (`bucket_drift`) for the bucket.
- Assert: no row for the translation id. As a control, the same call without the callback does report the translation, as missing_stored or whatever kind the drift returns for a NULL stored digest.

It must fail when the parentheses around `(d.digest IS NULL OR d.digest <> cur.crc)` in `bucket_drift` are removed. That is mutation M2 in the verdict.

### F4: the fast-path test pins the single `%`

Change the fast-path test so that the callback's predicate contains a literal `%` that only matches when it reaches MySQL as a single `%`.
- For example: the meta key is `_wcpos_scope%marker`, and the predicate is `meta_key = '_wcpos_scope%marker'`, an equality, not LIKE.
- If WordPress meta APIs mangle `%` in a key, write the meta row with `$wpdb->insert`.

It must fail when the fast path calls `product_scope_sql( "{$posts}.ID", true )`. That is mutation M1 in the verdict.

## Acceptance (wp-env, WC 11.3.1; never local composer or phpunit)

Run each through `~/.claude/bin/test-slot-run --wait 540`, in the foreground:
- `vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Sync/Test_Product_Digest_Scope.php`: OK, 8 tests.
- `vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/API/V2/Test_Catalog_Proxy_Products_Fast_Path.php`: OK, 14 tests.
- `vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Sync/Test_Integrity_Scan.php`: OK.
- Mutation M2 (drop the drift parentheses) fails the new F3 test. Restore with `git checkout -- includes/`.
- Mutation M1 (fast path `true`) fails the fast-path scope test. Restore the same way.
- `vendor/bin/phpcs` on the three changed files: clean.
- `git diff a669095df1bdbab4ceb90c753d8d8bd2ed53f0f2 -- includes/` contains only comment lines.

## Budget and stop rule

- About 60 changed lines in total.
- If F3 or F4 cannot be made to fail under its mutation, stop and report why, rather than changing source code.
