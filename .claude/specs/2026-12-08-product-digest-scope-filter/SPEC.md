# Implementation spec — `wcpos_product_digest_scope_sql`: one filter that scopes the product sync digest

Refs: woocommerce-pos#2926, wcpos-wpml#54, monorepo#3993. Design approved by Paul on 2026-12-08 ("Add the digest scope filter (recommended)").

## Goal

Add ONE public filter, `wcpos_product_digest_scope_sql`. It lets an extension (wcpos-wpml, wcpos-polylang) return an SQL predicate that narrows the **products id-space** (products and variations) of the integrity digest. Rows it excludes are not counted by the scan, not drilled, not listed and not served by the products fast path.

The problem it solves: WCML writes translations through direct `$wpdb`, so the stored digests for translation rows go stale. The POS never holds those rows, because the hydrated pull is language-filtered. The result is a scan that never matches and drill-downs that repeat forever.

With no callback, every query is byte-for-byte what it is today.

## Stakes

This is a new public hook on the core plugin, and the sync protocol reads it. A wrong scope makes the app miss or loop on real products, so treat correctness as must-be-right.

The default path (no callback) must not change by a single byte of SQL. No money paths are involved, and no combination table applies. The flag-off case is "no callback", and tests T1 and T9 cover it.

## In scope (the only files you may edit)

- `includes/Sync/Digest_Index.php`
- `includes/API/V2/Integrity_Controller.php`
- `includes/API/V2/Proxy/Products_Proxy_Behavior.php`
- `tests/includes/Sync/Test_Product_Digest_Scope.php` (new)
- `tests/includes/API/V2/Test_Catalog_Proxy_Products_Fast_Path.php` (add ONE test method; change nothing else)

## Out of scope (do not edit)

- `includes/API/V2/Changes_Controller.php`. Its product lanes stay unscoped:
  - the app uses `/changes/range-checksum` only for tax_rates;
  - it calls `/changes/revision-hash` only for ids it already wants, and those come from the drill-down, which this job scopes.
- `includes/API/V2/Digests_Controller.php`. It reaches the scope through `servable_product_ids()` and `published_product_ids()`; do not edit it.
- `includes/Sync/Integrity_Digest.php`, the write side. The stored table keeps every language. The scope is applied at read time, so changing the store language needs no rebuild.
- `includes/Sync/Collections.php`, `includes/Sync/Sync_Journal.php`, `includes/API/V2/Resolve_Controller.php`, `includes/Services/Settings.php`.
- `readme.txt`, any CHANGELOG, `languages/`, lockfiles, CI config, docs.

## Context

The products id-space is the `products` row in `Collections` (`includes/Sync/Collections.php:86-98`). Its digest has keys `select`, `id_column` = `p.ID`, `servable` = `servable_product_ids`, `published_ids` = `published_product_ids`, `live_rows`, `live_max`. Only the products row carries `servable`, so `isset( $digest['servable'] )` means "products id-space". Variations fold into it.

The digest is read in exactly these places, and ONE filter covers all of them:

| Site | Where | Id expression | Prepared? |
|---|---|---|---|
| A1 | `Digest_Index::bucket_aggregates`, current side (~line 590). Today it has a `WHERE` only when `$publish`. The scope must apply for products whether or not the request is publish-scoped. | `t.id` | yes |
| A2 | `Digest_Index::bucket_aggregates`, stored side (~line 604) | `d.object_id` | yes |
| B1 | `Digest_Index::bucket_drift`, changed / missing_stored branch (~line 696). Its `WHERE d.digest IS NULL OR d.digest <> cur.crc` has no parentheses; wrap it as `WHERE (d.digest IS NULL OR d.digest <> cur.crc)` **only when the scope is non-empty**. | `cur.id` | yes |
| B2 | `Digest_Index::bucket_drift`, deleted branch (~line 702) | `d.object_id` | yes |
| C | `Digest_Index::bucket_listing`, the `isset( $digest['servable'] )` branch (~line 761): append to `$servable_filter` | `cur.id` | yes |
| D | `Digest_Index::servable_product_ids` (`/digests` explicit-absence answer) | `catalog_post.ID` | yes |
| E | `Digest_Index::published_product_ids` (`/digests?status=publish`) | `p.ID` | yes |
| F | `Products_Proxy_Behavior::fast_response`: append right after the `Pos_Visibility::apply_to_sql_where` line (~line 166) | `"{$posts}.ID"` | **no** (the SQL is run unprepared) |
| G | `Integrity_Controller` scan cache key (~line 354): when the collection is `products` and the scope is non-empty, append the scope string to `$key_parts`. Do not append anything when it is empty, so today's key is unchanged and two store languages never share a cached aggregate. | n/a | n/a |

The following are deliberately **not** scoped; leave them as they are:

- `read_digests`. It answers "the digest for this id", not "which ids are members".
- `product_live_max_id_sql` and `max_id`. They only mark completion; extra empty buckets are harmless.
- `needs_product_rebuild`.
- Every orders and customers path.

Existing test patterns to copy:

- `tests/includes/Sync/Test_Integrity_Scan.php`:
  - `Sync_REST_Store_Test_Case` plus `use Seeds_Stored_Digests`;
  - the `scan()` and `scan_id()` helpers;
  - the hookless write at line 155: `$wpdb->update( $wpdb->posts, array( 'post_title' => 'Hookless title edit' ), array( 'ID' => $id ) );`;
  - cache tests at lines 119-166 (`remove_filter( 'wcpos_integrity_scan_cache_ttl', '__return_zero' )`, `digest_query_counter`).
- `tests/includes/Sync/Test_Digest_Index.php` shows direct `Digest_Index` calls.
- `tests/includes/API/V2/Test_Catalog_Proxy_Products_Fast_Path.php:488`, `test_fast_path_excludes_products_hidden_from_the_pos`, is the shape of the new fast-path test (it uses the `fast()`, `ids()` and `product()` helpers).

## Interfaces and constraints

### The filter

Apply it in exactly one place, the helper below:

```php
apply_filters( 'wcpos_product_digest_scope_sql', '', $id_expr )
```

- `$id_expr` (string) is a qualified SQL expression for a product-space post ID at the call site, such as `t.id` or `d.object_id`.
- The return value is an SQL boolean predicate over `$id_expr`, or `''` for no scope.

### The helper

Add to `Digest_Index`:

```php
/** @internal Sync read-side use only; extensions hook the filter, not this method. */
public static function product_scope_sql( string $id_expr, bool $prepared = true ): string
```

- If the filtered value is not a string, or is `''` after `trim()`, return `''`.
- Otherwise return `' AND (' . $predicate . ')'`, where `$predicate` has every `%` replaced by `%%` when `$prepared` is true. This works because a literal `%` in a query that later goes through `$wpdb->prepare` must be doubled; a predicate containing `LIKE '%s…'` would otherwise be read as a placeholder.
- Call the filter once per call of the helper. Do not cache the result in a static: tests change the callback between calls.

### Each site

Each site appends `self::product_scope_sql( <expr> )` (or `Digest_Index::product_scope_sql( "{$posts}.ID", false )` at F) to its existing WHERE.

- Gate the call on the products id-space at A1, A2, B1 and B2 (`isset( $digest['servable'] )`). C already sits inside that branch, and D, E and F are products-only methods.
- For A1, when the existing current-side scope is empty (the non-publish case), the appended clause needs its own `WHERE`. Strip the leading `' AND '` or build the WHERE so the default SQL stays exactly `... ) t' . $current_join . ''` when the scope is empty.

### The docblock

Put the hook's docblock at the `apply_filters` call in the WordPress style, as in `includes/Payments/Contract/Payment_Veto.php:92-116`. It must contain:

- A one-line summary: "Filters the SQL predicate that scopes the products id-space of the sync digest."
- Why it exists: rows the POS never receives (for example other-language translations) must be left out of the scan, the drill-down and the products listing, or their stored digests drift for good.
- How to write the predicate:
  - It is applied at read time to every digest read, on both the stored and the current side.
  - Write it as an **exclusion** (`{$id_expr} NOT IN (…)`) so that ids with no row in the extension's table, including deleted ones, stay in scope.
  - It must be deterministic within a request.
  - It must not use `$wpdb->prepare` placeholders. Escape values yourself (`esc_sql`, `absint`). Literal `%` is handled.
  - Return `''` for no scope.
- `@since 2.0.10`
- `@param string $scope   SQL predicate, default ''.`
- `@param string $id_expr Qualified SQL expression for the product or variation ID at the call site.`
- One usage example in the docblock: a WPML-style callback with `add_filter( 'wcpos_product_digest_scope_sql', function ( $scope, $id_expr ) { … }, 10, 2 );`, returning `"{$id_expr} NOT IN (SELECT element_id FROM {$wpdb->prefix}icl_translations WHERE element_type IN ('post_product','post_product_variation') AND language_code <> '" . esc_sql( $lang ) . "')"`.

Also update the `fast_response` docblock in `Products_Proxy_Behavior.php` (~line 135) to add one sentence saying the fast path does honour `wcpos_product_digest_scope_sql`.

## Tests

Write the tests first. Run T2 before any source change and paste its failing output into your report under NOTES.

Put them in the new `tests/includes/Sync/Test_Product_Digest_Scope.php`, extending `Sync_REST_Store_Test_Case`, with `use Seeds_Stored_Digests`.

**Fixture.**
- Create two simple products, `$kept` and `$translation`, in the same bucket. Use `bucket_size` 1000, which puts both in bucket 0 in a fresh test DB; assert it.
- Mark `$translation` with postmeta `_wcpos_scope_marker` = `1` through `update_post_meta` (the products are posts; this is not order data). Seed digests for both.
- The scoping callback returns:
  `"{$id_expr} NOT IN (SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key LIKE '%scope_marker')"`
  Note that `%s` is deliberately inside the LIKE; it exercises the `%` escaping.
- Remove the callback in `tearDown`.

**Tests.** Name each one `test_[feature]_[scenario]_[expected_result]`, put `( expected, actual )` in that order, and use `assertSame` where it fits.

- **T1, no callback.** The hookless write (as at Test_Integrity_Scan.php:155) to `$translation` makes bucket 0 of a products scan mismatch. `bucket_drift` returns `$translation` with status `changed`, and `bucket_listing` contains both ids. This is today's behaviour and must hold before and after.
- **T2, with the callback.**
  - After the same hookless write, bucket 0 of the products scan **matches**, both with and without `status=publish`.
  - Its `record_count` on both sides equals the count without `$translation`.
  - `bucket_drift` returns no row for `$translation`.
  - `bucket_listing` (with and without `status=publish`) contains `$kept` and not `$translation`.
- **T3, stable across two reads.** With the callback, two scans of the same window return identical bucket arrays (`assertSame`). Leave the cache disabled, as in the existing setUp.
- **T4, drift deleted branch.**
  - With the callback, a stored digest for an id that no longer has a post: insert a stored row with the marker meta, then delete the post with direct SQL, but keep the meta row so the marker still excludes it.
  - It is not returned as `deleted`. Without the callback it is.
  - If keeping the orphan meta row is awkward, use any other honest fixture where the predicate excludes `d.object_id`.
- **T5, `/digests` membership.** With the callback, `servable_product_ids( [ kept, translation ] )` and `published_product_ids( [ kept, translation ] )` return only `[ kept ]`. Without it, both ids.
- **T6, scan cache key.**
  - With the TTL enabled (copy the pattern at Test_Integrity_Scan.php:119), scan once with no callback, then scan the same window with the callback.
  - The second scan must not be served from the first scan's cache: count digest queries with `digest_query_counter`'s approach and expect 2. Its bucket must match where the first did not.
  - Clean both transients in `finally`.
- **T7, `%` in a prepared site.** Covered by the fixture predicate in T2 and T5. No separate test is needed unless the implementer finds that T2 would pass with the escaping removed. In that case, add one.
- **T8, the fast path.**
  - Add exactly one method to `Test_Catalog_Proxy_Products_Fast_Path.php`, modelled on line 488.
  - With a callback excluding one product (same marker approach), the fast path does not serve it, and still serves the other.
  - Because the fast path runs unprepared, the predicate's `%` must reach MySQL single: use the same `LIKE '%scope_marker'` predicate.
- **T9, default SQL identity.**
  - Capture every query (via the `query` filter) for one call each of `bucket_aggregates` (publish and not), `bucket_drift`, `bucket_listing` (publish and not), `servable_product_ids` and `published_product_ids`.
  - Do this twice: once with no callback, and once with a callback that returns `''`.
  - The two arrays must be `assertSame`.
  - Also assert that no captured query contains `wcpos_product_digest_scope` or `AND ()`.

## Do not

- Add an option, setting, table, column, constant or second filter.
- Add a deprecated alias, a `woocommerce_pos_*` hook, a static cache, locking, retries or fallbacks.
- Scope `read_digests`, `max_id`, `needs_product_rebuild`, the write side, orders or customers.
- Change any public signature other than adding `product_scope_sql`.
- Refactor or reformat code outside the lines you change.
- Edit readme.txt or a changelog.
- Push, open a PR or touch any remote.
- Read GitHub issues, PRs or comments.
- Create plan, notes or scratch files in the repo.

## Pre-authorised actions

- Edit and create the in-scope files.
- Start wp-env in YOUR worktree with the standalone binary `/Users/claude/.claude/jobs/6aeb525c/tmp/wpenv/node_modules/.bin/wp-env`.
  - First write `.wp-env.override.json` in the worktree root (gitignored): `{"plugins": ["https://downloads.wordpress.org/plugin/woocommerce.11.3.1.zip", "."]}`.
  - If `vendor/` is missing, run `<wp-env> run tests-cli --env-cwd=wp-content/plugins/<worktree dir name> composer install` inside the container. Never run a local composer.
- Run the acceptance commands below. Run `~/.claude/bin/wait-test-slot.sh` as its own command before each PHPUnit run.
- Commit on your worktree's branch: one commit, message `feat(sync): wcpos_product_digest_scope_sql filter scopes the product digest (#2926)`, ending with
  ```
  Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
  Claude-Session: https://claude.ai/code/session_01RwErEqBaEP6CLMZKqd5FEq
  ```
- At the end, run `<wp-env> destroy --force` in your worktree, answering yes if prompted.

## Budget

- Max non-test lines changed: 90
- Max total lines changed: 500

If you are about to exceed either, STOP and report why. Never strip tests, docblocks or comments to fit. Run every command in the foreground. Your wall-clock limit is 3 hours; at that point stop and report partial state, never leaving a mutation applied.

## Acceptance criteria (runnable)

These run from the worktree root. `<dir>` is the worktree's directory name, which is where wp-env mounts the plugin. Check the mount with `<wp-env> run tests-cli ls wp-content/plugins` if unsure.

```sh
<wp-env> run tests-cli --env-cwd=wp-content/plugins/<dir> vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Sync/Test_Product_Digest_Scope.php
<wp-env> run tests-cli --env-cwd=wp-content/plugins/<dir> vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/API/V2/Test_Catalog_Proxy_Products_Fast_Path.php
<wp-env> run tests-cli --env-cwd=wp-content/plugins/<dir> vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Sync/Test_Integrity_Scan.php
<wp-env> run tests-cli --env-cwd=wp-content/plugins/<dir> vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Sync/Test_Digest_Index.php
<wp-env> run tests-cli --env-cwd=wp-content/plugins/<dir> vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Sync/Test_Digest_Index_HPOS.php
<wp-env> run tests-cli --env-cwd=wp-content/plugins/<dir> vendor/bin/phpcs includes/Sync/Digest_Index.php includes/API/V2/Integrity_Controller.php includes/API/V2/Proxy/Products_Proxy_Behavior.php tests/includes/Sync/Test_Product_Digest_Scope.php
```

Each must exit 0, and each PHPUnit run must report a non-zero `Tests:` count. The phpcs line must add no new errors; compare against the base for the three source files if they already carry errors.

## Reviewer reruns (the reviewer runs these, not you)

- Each mutation below, applied alone, must make a named test fail:
  - A1 scope removed: T2 fails.
  - A2 removed: T2.
  - B1 removed: T2.
  - B2 removed: T4.
  - C removed: T2.
  - D removed: T5.
  - E removed: T5.
  - F removed: T8.
  - G removed: T6.
  - `%%` escaping removed: T2 or T5.
  - The empty check changed so that `''` still emits `AND ()`: T9.
- SQL identity against the base: the T9 capture on `ed21ec58` (base, no helper) versus the head with no callback must be byte-identical.
- `pnpm run test:unit:php` (the full suite), plus the SQLite digest tests (`Test_Digest_Off_On_Sqlite*`).

## Environment

- Network: yes (the wp-env image and WooCommerce zip).
- Nothing in wp-env is running yet for your worktree.

## Output expected

End with: STATUS / CHANGED (files and line counts) / ACCEPTANCE (each command plus its `Tests:` line and exit code) / NOT DONE / QUESTIONS / NOTES (including T2's pre-implementation failing output) / BEHAVIOUR CHANGES. Include the commit SHA and the branch name. If the spec is ambiguous or wrong, stop and ask under QUESTIONS; do not guess.
