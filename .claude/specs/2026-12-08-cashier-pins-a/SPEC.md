# Spec 634-A: two store values, "Cashier PINs" and "Lock the till" (woocommerce-pos, lane `next`, roadmap#634)

Read first, in this order:
- `/Users/claude/.claude/jobs/6aeb525c/tmp/perm/impl-common.md`, the ground rules (binding);
- `/Users/claude/agent/handoff/perm-634-contract/DESIGN.md`, the settled design;
- `/Users/claude/agent/handoff/perm-634-map/MAP.md` §3, the code map.

Branch: `feat/634-pin-store-values` from `origin/next`. Copy this file into `.claude/specs/2026-12-08-cashier-pins-a/SPEC.md` as your first commit. wp-env ports: 8950/8951, in a `.wp-env.override.json` copied from `/Users/claude/Projects/woocommerce-pos/.claude/worktrees/digest-scope-filter/.wp-env.override.json` with the ports changed. That file is gitignored; do not commit it.

## Goal

The store has two new values, served to the app on the store object and set on the Checkout (till) settings screen:
- **"Cashier PINs"**, `till_cashier_pins`, bool, default false;
- **"Lock the till"**, `till_lock_after`, one of `never` (default), `after_sale`, `1`, `5`, `15` or `30`, with labels "Never", "After each sale", "After 1 minute", "After 5 minutes", "After 15 minutes" and "After 30 minutes".

Both are store-only and are not added to `till_locks`. Help text under "Cashier PINs", one line, translatable: "PINs stop someone at a shared till. In the browser, the WordPress login is the boundary. Users who manage the POS and can edit the user set PINs, on the user's profile."

## Stakes

This is a store setting that feeds the client, so Medium tier. A wrong default changes nothing for a store that has not opted in, so test the default carefully. There are no money paths, so no combination table.

## In scope

- `includes/Services/Settings/Checkout_Section.php`
- `includes/Services/Settings.php` (`till_settings()` only)
- `includes/Abstracts/Store.php`
- `packages/settings/src/screens/checkout/till-settings.tsx`
- `packages/settings/src/screens/checkout/index.tsx`, only if the new fields need wiring there
- `tests/includes/Services/Settings/Test_Checkout_Section.php`
- `tests/includes/Abstracts/Test_Store_Abstract.php`
- `tests/includes/API/Test_Stores_API.php`
- `tests/includes/API/Test_Settings_API.php`
- `tests/includes/Services/Test_Permissions_Stamp.php`
- `packages/settings/src/screens/checkout/till-settings.test.tsx`
- `.claude/specs/2026-12-08-cashier-pins-a/SPEC.md` (new)

## Out of scope

Everything else, in particular:
- `includes/Services/Permissions_Stamp.php`: the new props reach the fingerprint through `get_settings_fingerprint_data()` with no change;
- `till_locks` defaults;
- any PIN storage or route (specs B and C);
- lockfiles and CI.

## Interfaces

Follow the #2953 pattern exactly for the existing `till_auto_show_receipt` and similar keys:
- defaults;
- `merge()` treats null as no change;
- `sanitize()`: cast to bool for the first key; for the enum, use the whitelist and fall back to `never`;
- `endpoint_args()` with a `validate_callback`. An unknown enum value is a 400 from the settings route, not silently coerced; match what the existing enum-like keys do;
- `Settings::till_settings()` returns both;
- `Abstracts\Store`: `$data` defaults (`cashier_pins` => false, `lock_after` => 'never'), `set_woocommerce_pos_settings()` reads them, and getters `get_cashier_pins(): bool` and `get_lock_after(): string`.

## Tests (write first, see each fail)

1. `test_checkout_section_cashier_pins_defaults_off_and_lock_after_never`
2. `test_checkout_section_lock_after_rejects_unknown_value` (sanitize falls back; the route returns 400)
3. `test_store_serves_cashier_pins_and_lock_after` (stores route and settings route)
4. `test_permissions_stamp_moves_when_cashier_pins_toggled`, in `Test_Permissions_Stamp.php`
5. JS: `till-settings.test.tsx` renders the toggle and the select, and saving sends `till_cashier_pins` and `till_lock_after`.
6. A flag-off check: with defaults, the store object has `cashier_pins === false` and `lock_after === 'never'`, and the stamp equals the stamp computed before this change. Assert that the stamp parts contain the two new props with their defaults, and nothing else new.

## Mutations (apply each, show the failing test, revert)

- M1: default `till_cashier_pins` true. Test 1 must fail.
- M2: sanitize accepts any string for `till_lock_after`. Test 2 must fail.
- M3: drop `cashier_pins` from `set_woocommerce_pos_settings()`. Test 3 or 4 must fail.

## Acceptance

- The named PHP tests, via test-slot-run with filters.
- `pnpm --filter @wcpos/settings test -- till-settings` (or the package's equivalent; find it in `packages/settings/package.json`) with `--maxWorkers=2`.
- `vendor/bin/phpcs` on the changed PHP files, inside tests-cli.
- Line budget: at most 300 added production lines (PHP plus TSX). Stop and report if exceeded.

## Do not

- Add a new option, table or meta.
- Touch `till_locks`.
- Add PIN logic.
- Push, open a PR or comment.
