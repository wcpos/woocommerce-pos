# Codex job spec, addition: "See other cashiers' sales" is only hidden at the till

## Goal

`view_others_woocommerce_pos_sales` (row `view_others_sales`, label "See other cashiers' sales") has tier `store` in `includes/Services/Permission_Registry.php` (about line 246). But no server code in free or Pro reads it. Only the app narrows the order and report lists, on the device. The real server limit is issue #3068 (milestone v2.1.1).

After this job the entry's `'tier'` is `'till'`. The Access screen then draws that row with "Only hidden at the till." and the docs link, through the existing till branch in `packages/settings/src/screens/access/index.tsx`. No screen code changes.

The Orders row note already reads only "Not enforced yet. Coming in a later update." (SPEC.md, already committed), so there is no "For a real limit" sentence left to remove.

## In scope (the only files you may edit)

- `includes/Services/Permission_Registry.php`: change only that one `'tier'` value.
- `tests/includes/Services/Test_Permission_Registry.php`

## Out of scope

Everything else, including:

- `index.tsx`, `index.test.tsx` and the JSON locale file;
- the Activator, defaults, notes and labels;
- `languages/**`.

## Tests

In `test_two_point_one_rows_are_registered_with_their_kind_tier_and_split`, the expected tier for `view_others_woocommerce_pos_sales` becomes `'till'`.

Add one assertion to `test_page_permissions_are_page_rows_introduced_in_two_point_two`, or to a new short test named `test_view_others_sales_row_is_hidden_at_the_till`:

- `Permission_Registry::access_screen()` gives row `view_others_sales` tier `'till'`;
- its `note` is `null`;
- its `capabilities` are exactly `array( 'view_others_woocommerce_pos_sales' )`.

## Acceptance commands (run each from the worktree root; all must pass)

```
/Users/claude/.claude/jobs/0ee1b0b5/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Services/Test_Permission_Registry.php
```

```
/Users/claude/.claude/jobs/0ee1b0b5/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpcs includes/Services/Permission_Registry.php
```

The test file already has 29 phpcs errors on `next`. Do not run phpcs on it, and do not reformat it.

## Budget

- 1 source line.
- About 15 test lines.

## Stop rule

Stop and report if any file under `includes/` other than `Permission_Registry.php` reads `tier` (tests are not covered by this rule) (the `row.tier === 'till'` check in `index.tsx` is the expected reader and is not a stop), or if another test asserts `'store'` for this capability outside the in-scope file.

Do not commit, push or open a PR.
