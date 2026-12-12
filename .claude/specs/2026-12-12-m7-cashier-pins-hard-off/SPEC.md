# Codex job spec — Cashier PINs stay off in 2.1.0: hide the toggle, hard-off server-side (2.1.0 gap list M7)

## Goal

In 2.1.0, Cashier PINs ship dormant. The PIN profile field and hashed PIN stay; PINs are announced in 2.1.1. Today on `next`, the wp-admin Checkout > Till screen shows a "Cashier PINs" toggle. Turning it on opens `POST /wcpos/v1/auth/pin` and puts a `pin_verifier` in the auth payload, while the app ignores the setting.

When this job is done:
- The toggle is gone from the wp-admin screen.
- The settings API cannot turn `till_cashier_pins` on: a PATCH of `true` saves `false`, and a stored `true` reads `false`.
- `/wcpos/v1/auth/pin` refuses with `403 wcpos_pin_disabled`.
- `pin_verifier` is always `null`.

All four hold even when something else reports a store's PINs as on. This covers Pro's per-store override, which replaces `Store::get_cashier_pins()`, and a `wcpos_checkout_settings` filter. One private constant decides all of it, so 2.1.1 flips one line.

## Stakes

- This is an auth surface: a PIN sign-in route on the core plugin. A miss here leaves a PIN sign-in open in 2.1.0 with four release gates still open.
- Fail closed everywhere.
- No money paths. No combination table: a single flag, and the flag-off case IS the job. The flag-on case stays covered by the existing PIN tests, which turn the seam on.

## In scope (the only files you may edit)

- `includes/Services/Cashier_Pin.php`
- `includes/Services/Settings/Checkout_Section.php`
- `includes/API/V1/Auth.php`
- `includes/Services/Auth.php`
- `packages/settings/src/screens/checkout/till-settings.tsx`
- `packages/settings/src/screens/checkout/till-settings.test.tsx`
- `tests/includes/API/Test_Settings_API.php`
- `tests/includes/API/Test_Auth_Pin_Route.php`
- `tests/includes/API/Test_Pin_Session_Ceiling.php`
- `tests/includes/API/Test_Pin_Session_Ceiling_Multisite.php`
- `tests/includes/API/Test_Stores_API.php`
- `tests/includes/Services/Test_Auth_Pin_Verifier.php`
- `tests/includes/Services/Test_Permissions_Stamp.php`
- `tests/includes/Services/Settings/Test_Checkout_Section.php`
- `tests/includes/Abstracts/Test_Store_Abstract.php`

## Out of scope (do not edit)

- `includes/Services/Settings.php`: `till_settings()` reads through the section's `read()`, so it follows `compose()` with no change.
- `includes/Abstracts/Store.php`
- `packages/settings/src/screens/checkout/index.tsx`: the `till_cashier_pins` type stays.
- `packages/settings/src/translations/**`: the strings stay for 2.1.1.
- Anything under `includes/Services/Pin_Session_Ceiling.php`, the profile PIN field, and `Cashier_Pin`'s existing methods.
- Lockfiles (`pnpm-lock.yaml` is generated and untracked; do not add it), CI config, docs, `CHANGELOG*`, `readme.txt`.

## Context

- Route gate: `includes/API/V1/Auth.php` around L260, in `verify_pin()`:
  `if ( ! $store instanceof Store || ! $store->get_cashier_pins() ) { return $refuse( 'wcpos_pin_disabled', …, 403 ); }`
  `Cashier_Pin` is already imported there.
- Verifier gate: `includes/Services/Auth.php` around L1291, `private function pin_verifier( WP_User $user ): ?array`. It returns the verifier when any accessible store has `get_cashier_pins()`.
- Settings pipeline (`includes/Services/Settings/Abstract_Section.php`):
  - `read()` = `migrate()` → defaults → `compose()` → `wcpos_checkout_settings` filter → `redact()`.
  - `write()` = `sanitize()` → `update_option`.
  - `Checkout_Section` already overrides `sanitize()`: around L182, `till_cashier_pins` goes through `rest_sanitize_boolean`. It has no `compose()` override yet.
  - Do NOT force the value in `redact()` or after the filter. Pro's tests set the site value through the `wcpos_checkout_settings` filter, and that must keep working.
- wp-admin toggle: `packages/settings/src/screens/checkout/till-settings.tsx` around L208–L214, a `<Toggle label={t('checkout.till_cashier_pins')} …/>` inside the "Store-only" div that also holds Lock the till.
- Existing PHP tests turn PINs on with `update_option( 'woocommerce_pos_settings_checkout', array( 'till_cashier_pins' => true ) )`. After this change those tests need the release seam turned on. That is the only change allowed to them.

## Interfaces and constraints

1. **`includes/Services/Cashier_Pin.php`**: add, after the existing constants:
   ```php
   /**
    * Cashier PINs ship dormant in 2.1.0 and are announced in 2.1.1 (2.1.0 gap list C1, M7): until this is true the
    * settings API cannot turn them on, /wcpos/v1/auth/pin refuses and no pin_verifier is served, whatever a store reports.
    */
   private const RELEASED = false;

   /**
    * Test seam over RELEASED; null follows the constant.
    *
    * @var bool|null
    */
   private static $released_for_tests = null;

   /** Whether Cashier PINs are released in this version. */
   public static function released(): bool {
   	return self::$released_for_tests ?? self::RELEASED;
   }

   /**
    * Test seam: force the release switch; null restores RELEASED.
    *
    * @param bool|null $released Forced value, or null.
    */
   public static function set_released_for_tests( ?bool $released ): void {
   	self::$released_for_tests = $released;
   }
   ```
   Match the file's existing docblock and tab style.
2. **`Checkout_Section::sanitize()`**: replace the `till_cashier_pins` block:
   - when `! Cashier_Pin::released()`, set `$settings['till_cashier_pins'] = false` (always, key present or not);
   - otherwise keep today's `array_key_exists` + `rest_sanitize_boolean`.

   The endpoint `validate_callback` (`is_bool`) stays as it is: `true` is accepted and saved as `false`, so a PATCH with other keys still succeeds.
3. **`Checkout_Section::compose( array $settings ): array`**: a new override. When `! Cashier_Pin::released()` it sets `$settings['till_cashier_pins'] = false`. It returns `$settings`. Add a one-line docblock naming the reason, plus the `@param`/`@return` tags the file uses. Import `Cashier_Pin` with a `use` line.
4. **`API/V1/Auth.php` `verify_pin()`**: the existing refusal condition becomes
   `if ( ! Cashier_Pin::released() || ! $store instanceof Store || ! $store->get_cashier_pins() )`.
   Same code, message and status. Nothing else in the method changes. Attempts must stay uncounted.
5. **`Services/Auth.php` `pin_verifier()`**: first statement:
   `if ( ! Cashier_Pin::released() ) { return null; }`
   Import `Cashier_Pin` if the file does not already. Extend the docblock's first sentence with "and Cashier PINs are released".
6. **`till-settings.tsx`**: delete the Cashier PINs `<Toggle …/>` element, and only that. The Lock the till block and the wrapping div stay. Update the `{/* Store-only … */}` comment if it names PINs. Remove any import that becomes unused.

## Tests

### PHP: new tests

Follow the CLAUDE.md conventions: Arrange / Act / Assert, `assertSame` / `assertTrue` / `assertFalse`, and expected value first.

a. In `tests/includes/API/Test_Settings_API.php`, add `test_checkout_cashier_pins_cannot_be_turned_on_through_the_settings_api`. For each route in `array( '/wcpos/v1/settings/checkout', '/wcpos/v2/settings/checkout' )`:
   - `post_settings( $route, array( 'till_cashier_pins' => true ) )` answers 200.
   - Its response data has `till_cashier_pins` === false.
   - `get_option( 'woocommerce_pos_settings_checkout' )['till_cashier_pins']` === false.
   - A GET of the route answers false.
   - `Settings::instance()->till_settings()['till_cashier_pins']` === false.

b. Same file: `test_checkout_cashier_pins_stored_on_reads_off`:
   - `update_option( 'woocommerce_pos_settings_checkout', array( 'till_cashier_pins' => true ) )`.
   - Then a GET of `/wcpos/v2/settings/checkout` answers false.
   - `Settings::instance()->till_settings()['till_cashier_pins']` === false.
   - `wcpos_get_store()->get_cashier_pins()` === false. Build the store the way `Test_Store_Abstract::test_store_cashier_pins_and_lock_after_reach_store_record` does, if `wcpos_get_store()` caches.

c. In `tests/includes/API/Test_Auth_Pin_Route.php`, add `test_pin_route_refuses_while_unreleased_even_when_the_store_reports_pins_on`:
   - `Cashier_Pin::set_released_for_tests( false )`.
   - Add a `wcpos_checkout_settings` filter that returns the settings with `till_cashier_pins` => true. This stands in for Pro's per-store override.
   - Assert the precondition `wcpos_get_store()->get_cashier_pins()` is true.
   - Pin as the class's caller with a valid PIN.
   - Expect `assert_error( 403, 'wcpos_pin_disabled', … )` and `assert_nothing_counted()`.
   - Remove the filter in the test.

d. In `tests/includes/Services/Test_Auth_Pin_Verifier.php`, add `test_user_data_pin_verifier_null_while_unreleased_even_when_the_store_reports_pins_on`:
   - Use the same false seam and filter as (c).
   - The cashier has a PIN (`Cashier_Pin::set`).
   - Assert the precondition `Cashier_Pin::verifier( $cashier->ID )` is not null.
   - Then `get_user_data()['pin_verifier']` is null, with the key present.

e. In `tests/includes/Services/Settings/Test_Checkout_Section.php`, add `test_checkout_section_cashier_pins_write_saves_off_while_unreleased`:
   - Seam false.
   - `( new Checkout_Section() )->write( array( 'till_cashier_pins' => true ) )`. Build the section the way the file's other tests do.
   - The stored option's `till_cashier_pins` === false, and `read()['till_cashier_pins']` === false.

### PHP: existing tests

Run the in-scope test files. In every existing test that now fails only because PINs are dormant:
- Turn the seam on with `Cashier_Pin::set_released_for_tests( true )`:
  - in `setUp()` for the whole-class PIN files (`Test_Auth_Pin_Route`, `Test_Pin_Session_Ceiling`, `Test_Pin_Session_Ceiling_Multisite`, `Test_Auth_Pin_Verifier`);
  - otherwise as the first line of that test.
- Reset it with `Cashier_Pin::set_released_for_tests( null )` in that class's `tearDown()`. Add a `tearDown()` calling `parent::tearDown()` if the class has none, and keep the class's existing method naming.

Do not change any existing assertion, data value or test name. If an existing test still fails with the seam on, stop and report it.

### JS: `till-settings.test.tsx`

- In `shows Cashier PINs off and Lock the till at Never by default, with no cashier lock`:
  - drop the `switchState('Cashier PINs')` line and the help-text `getByText` assertion;
  - keep the rest;
  - rename it to `shows Lock the till at Never by default, with no cashier lock`.
- In `reads the stored Cashier PINs and Lock the till`:
  - drop the PIN line and `till_cashier_pins: true` from `settings`;
  - rename it to `reads the stored Lock the till`.
- In `saves Cashier PINs and Lock the till`:
  - drop the PIN click and its `mutate` expectation;
  - change `toHaveBeenCalledTimes(2)` to `1`;
  - rename it to `saves Lock the till`.
- Add no test asserting the toggle is absent.

## Do not

- Add a filter, action, option, setting, constant outside `Cashier_Pin`, or a feature flag other than `RELEASED`.
- Change the `till_cashier_pins` endpoint arg, its default, or the REST response shape (the key stays, reading `false`).
- Touch `Store`, `Settings::till_settings()`, Pro, translations, the profile PIN field or `Pin_Session_Ceiling`.
- Refactor or reformat code outside the change.
- Create plan, notes or scratch files.
- Commit or push.

## Pre-authorised actions

- Run phpunit, phpcs, vitest and eslint as listed under Acceptance.
- `node_modules` is already installed; do not run `pnpm install`.
- Read WooCommerce/WordPress sources in `~/.wp-env`.

## Budget

- Non-test lines changed: 60
- Total lines changed: 330

## Acceptance criteria (runnable)

Run each from the worktree root. `W` is `/Users/claude/.claude/jobs/b7c35514/tmp/wpenv/node_modules/.bin/wp-env`; write it out literally. The wp-env is already running for this worktree. Do not start, stop or destroy it.

```bash
~/.claude/bin/test-slot-run --wait 600 /Users/claude/.claude/jobs/b7c35514/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/API/Test_Settings_API.php
~/.claude/bin/test-slot-run --wait 600 /Users/claude/.claude/jobs/b7c35514/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/API/Test_Auth_Pin_Route.php
~/.claude/bin/test-slot-run --wait 600 /Users/claude/.claude/jobs/b7c35514/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/API/Test_Pin_Session_Ceiling.php
~/.claude/bin/test-slot-run --wait 600 /Users/claude/.claude/jobs/b7c35514/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/API/Test_Stores_API.php
~/.claude/bin/test-slot-run --wait 600 /Users/claude/.claude/jobs/b7c35514/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Services/Test_Auth_Pin_Verifier.php
~/.claude/bin/test-slot-run --wait 600 /Users/claude/.claude/jobs/b7c35514/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Services/Test_Permissions_Stamp.php
~/.claude/bin/test-slot-run --wait 600 /Users/claude/.claude/jobs/b7c35514/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Services/Settings/Test_Checkout_Section.php
~/.claude/bin/test-slot-run --wait 600 /Users/claude/.claude/jobs/b7c35514/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpunit -c .phpunit.xml.dist tests/includes/Abstracts/Test_Store_Abstract.php
/Users/claude/.claude/jobs/b7c35514/tmp/wpenv/node_modules/.bin/wp-env run --env-cwd='wp-content/plugins/woocommerce-pos' tests-cli -- vendor/bin/phpcs includes/Services/Cashier_Pin.php includes/Services/Settings/Checkout_Section.php includes/API/V1/Auth.php includes/Services/Auth.php
~/.claude/bin/test-slot-run --wait 600 pnpm --filter @wcpos/settings exec vitest run --maxWorkers=2 src/screens/checkout/till-settings.test.tsx
pnpm --filter @wcpos/settings exec eslint src/screens/checkout/till-settings.tsx src/screens/checkout/till-settings.test.tsx
```

- Every phpunit run must print `OK`. Check each `Tests:` count is above zero.
- The new tests (a)–(e) must be among them.
- Vitest must pass all tests in the file.
- phpcs and eslint must be clean.

The multisite file runs only under `.phpunit.multisite.xml.dist`; the reviewer runs it, not Codex.

## Reviewer reruns (not for Codex)

- All of the above.
- `pnpm run test:unit:php:multisite --filter Pin_Session_Ceiling_Multisite`.
- New tests (a)–(e) against the base production files, which must fail.
- Mutations: drop each of the four `released()` checks in turn.
- CI on the head for the full suite.

## Environment

- wp-env for this worktree: WooCommerce 11.3.2, tests on port 9077, `vendor/` installed in tests-cli.
- `node_modules` installed from a CI-style `--lockfile-only` lockfile.

## Output expected

`STATUS: done | stopped`, then CHANGED (file:line, one line each), ACCEPTANCE (command → result with test counts), NOT DONE / QUESTIONS, BEHAVIOUR CHANGES.
