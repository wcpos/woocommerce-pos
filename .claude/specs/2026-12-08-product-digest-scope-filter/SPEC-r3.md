# Spec round 3: product digest scope filter (#2926, PR #2976)

Base: `5fc12aa65091e89d16e0b5d368c99c505ee0436a` on branch `feat/product-digest-scope-filter`. The spec commit sits on top of it.
Source: the second independent re-derive, `/Users/claude/agent/handoff/pos-2976-rederive/VERDICT-r2.md`, findings F1–F5 and mutations M1, M2 and M6. Read it first.

The verdict is APPROVE. This round lands its should-fix items and nits. Executable code under `includes/` does not change: comment lines only.

## In scope (files)

1. `includes/Sync/Digest_Index.php`: the `wcpos_product_digest_scope_sql` docblock text only (F1, F5).
2. `tests/includes/Sync/Test_Product_Digest_Scope.php`: new assertions and tests (F2, F3, F4).

## Out of scope

- Any other file.
- Any executable line in `includes/`.
- The filter name and arguments, and `@since`.
- `Test_Catalog_Proxy_Products_Fast_Path.php`.

## Changes

### F1: the example has a null-language guard

In the docblock's WPML example, right after `$lang` is resolved, add:

```
if ( null === $lang || '' === $lang ) {
    return $scope;
}
```

A no-language scope must pass the incoming scope through unchanged. Add one sentence to the guidance: when the extension cannot name the language, return `$scope` unchanged; never build a predicate from an empty value. Keep everything else in the example as it is.

### F5: the docblock wording is accurate

Replace "applied at read time to every digest read, on both the stored and the current side, and to the products fast path" with wording to this effect: "applied at read time to every read that decides which products and variations belong to the digest id-space (the scan, the drill-down, the listing and the `/digests` membership answers), on both the stored and the current side, and to the products fast path".

### F2: the app's real `/digests` path is tested

Extend `test_digest_scope_membership_answers_drop_excluded_ids`, or add a sibling test, so that, with the scope on, the excluded translation is absent from `servable_product_ids( $ids, true )` (publish mode).
- Preferred, if the test case's REST helpers make it straightforward: also dispatch `GET /wcpos/v2/digests` with `include=<both ids>&status=publish&absence=explicit` through `$this->wp_rest_get_request()`, and assert that the translation comes back `deleted: true` while the original comes back with its digest.
- If the request shape differs, read `includes/API/V2/Digests_Controller.php` and match it.

It must fail under mutation M2: in `servable_product_ids`, apply the scope only when `$publish` is false.

### F3: default-SQL pins

Add a test, `test_digest_scope_no_callback_default_sql_shape`. With no callback, capture the queries with the existing `capture_digest_queries()` helper or the same mechanism, and assert:
- the drift query contains the literal `' WHERE d.digest IS NULL OR d.digest <> cur.crc UNION ALL'`;
- the non-publish products aggregate's current side has no `WHERE`. Assert the exact substring the base SQL has. Read the base query in `bucket_aggregates` at `ed21ec5819db8c354e95a51053d3432b73c747ba` to pick it, e.g. via `git show ed21ec58:includes/Sync/Digest_Index.php`.

It must fail under mutation M1: in `bucket_drift`, always wrap `(d.digest IS NULL OR d.digest <> cur.crc)`, even with no scope.

### F4: the guard is tested

Add `test_digest_scope_non_string_or_blank_callback_is_ignored`.
- A callback returning `null` gives `Digest_Index::product_scope_sql( 't.id' )` = `''`.
- A callback returning `'  '` gives `''`.

It must fail under mutation M6: the guard reduced to `'' === $predicate`.

## Acceptance (wp-env, WC 11.3.1; never local composer or phpunit)

Run each through `~/.claude/bin/test-slot-run --wait 540`, in the foreground:
- `tests/includes/Sync/Test_Product_Digest_Scope.php`: OK.
- `tests/includes/API/V2/Test_Catalog_Proxy_Products_Fast_Path.php`: OK.
- `tests/includes/Sync/Test_Integrity_Scan.php`: OK.
- `tests/includes/Sync/Test_Digest_Index.php`: OK.
- Each of M1, M2 and M6 fails the named new test or assertion. Restore with `git checkout -- includes/`.
- `vendor/bin/phpcs` on the two changed files: clean.
- `git diff 5fc12aa65091e89d16e0b5d368c99c505ee0436a -- includes/` contains only comment lines.

## Budget and stop rule

- About 80 changed lines.
- If a test cannot be made to fail under its mutation, stop and report why. Do not touch source code.
