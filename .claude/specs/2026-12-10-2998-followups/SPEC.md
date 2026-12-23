# Spec — #2998 follow-ups: pin uninstall of PIN meta, empty credentials on both callers, the token-user guard; fix one docblock

Lane `next`. Base 479b3dd32c57ae9301c72b3d41b1336e963b4d8c (origin/next, #2998 merged as 06661c47).

## Goal
#2998 (cashier PIN sessions) is merged. The front desk asked for one follow-up PR that adds tests pinning what the code does **now** and fixes one stale docblock. **No production behaviour changes.** Every test below must pass on the base as is. If one fails on the base, that is a finding: stop and report it (see Stop rule). Do not change production code to make it pass.

## Stakes
Auth and token issuance (High tier). Tests only, plus one comment. A wrong test that passes vacuously is the main risk, so each test carries a mutation that must fail it.

## In scope (the only files you may edit)
- `tests/includes/Test_Uninstall.php`
- `tests/includes/API/Test_Pin_Session_Ceiling.php`
- `tests/includes/API/Test_Auth_Pin_Route.php`
- `tests/includes/Templates/Test_Frontend.php`
- `includes/Services/Credential_Lockout.php` (the class docblock at L12-17 only)

## Out of scope
Every other file. In particular `uninstall-functions.php`, `includes/Services/Auth.php`, `includes/API/V1/Auth.php`, `includes/Templates/Frontend.php`, `includes/Services/Cashier_Pin.php`, `templates/pos.php`.

## Context (facts read on the base)
- `Services\Auth::get_user_data( WP_User $user, bool $is_web_frontend = false, bool $pin = false ): array` (includes/Services/Auth.php:768). It returns `array()` when it cannot mint or reuse a session:
  - `$inherited = ! $pin && $this->token_is_pin() && $user->ID === $this->token_user_id();` (L770). An inherited call whose own parent session is not live returns `array()` (L778-780).
  - The token pair or the reuse fails (`is_wp_error`) → `array()` (L785-787, L797-799).
- It has exactly two production callers:
  1. **The PIN route** `includes/API/V1/Auth.php:328`: `get_user_data( $target, false, true )`. On `array()` it answers `$refuse( 'wcpos_pin_session_failed', ..., 500 )` (L329-331). The route is registered for v1 and v2; the existing tests dispatch `/wcpos/v2/auth/pin`.
  2. **The /pos page** `includes/Templates/Frontend.php:83`: `$this->wp_credentials = $auth_service->get_user_data( $user, true );`. The page is then rendered anyway. `footer()` (registered on `wcpos_footer` in `get_template()`) prints `var initialProps = <json>;`, and the JSON contains `wp_credentials` (L318).
- A public seam that makes a fresh mint fail: the filter `wcpos_jwt_refresh_token_before_sign` (Auth.php ~L647). Setting the token's `exp` to the past makes `validate_token()` reject the just-signed refresh token. `generate_token_pair()` then discards the recorded session and returns a `WP_Error` (L709-713).
- A PIN bearer whose parent is revoked: see `test_pin_ceiling_web_frontend_revoked_parent_mints_nothing` (Test_Pin_Session_Ceiling.php ~L630). The helpers `pin_session()` (L731), `password_session()`, `become()`, `sign_out()` and `reauthenticate()` live in that class.
- `get_template()` (Frontend.php:45) ends with `include wcpos_locate_template( 'pos.php' ); exit;`. `pos.php` fires `do_action( 'wcpos_footer' )` (templates/pos.php:115). A test can render the real page without reaching `exit`: hook a callback on `wcpos_footer` at priority 99 (after `footer()` at 10) that throws a sentinel exception, and capture output with `ob_start()`. Test_Frontend.php:103-140 already drives `get_template()` this way with a thrower (`$past_gate`), and sets `$_SERVER['HTTPS'] = 'on'` with restore. `no_cache()` checks `headers_sent()`. `Lifecycle_Events::report_app_opened()` runs before the include: block outbound HTTP in the test with a `pre_http_request` filter that returns a canned response, and remove it in `finally`.
- Uninstall: `woocommerce_pos_uninstall_user_meta()` (uninstall-functions.php:130) deletes every user meta key LIKE `_woocommerce_pos_%`, `_wcpos_%` or `wcpos_%`, keeping only `_woocommerce_pos_refresh_tokens` while Pro is installed. `woocommerce_pos_uninstall_network()` calls it. The Cashier PIN keys are `Cashier_Pin::META_KEY` (`_wcpos_pin`), `FAILURES_META_KEY` (`_wcpos_pin_failures`) and `DISABLED_META_KEY` (`_wcpos_pin_disabled`) (includes/Services/Cashier_Pin.php:29-35). Model the new tests on `test_uninstall_network_removes_user_meta_and_the_integrity_result_once` and `test_uninstall_network_pro_installed_keeps_refresh_tokens` (Test_Uninstall.php:216-260): same Pro-installed toggle, same call.
- `Credential_Lockout.php:12-17` says the cashier PIN route counts toward the one account lockout. It does not. The PIN route (V1/Auth.php:279-308) uses only the `*_bucket_*` methods, with one bucket per peer and one per cashier (`PIN_PEER_LIMIT`, `PIN_CASHIER_LIMIT`, `PIN_WINDOW`). `Cashier_Pin::reset_failures` clears the per-cashier bucket (Cashier_Pin.php:248).

## Work
### T1 — uninstall removes the PIN meta (Test_Uninstall.php)
One test, `test_uninstall_network_removes_cashier_pin_meta_with_and_without_pro`:
- For a user, add all three PIN keys, via the constants.
- Run `woocommerce_pos_uninstall_network()` once with Pro not installed, assert all three are `''`.
- Re-add them, run it with Pro installed, assert all three are `''` again.
- Follow how the neighbouring tests toggle Pro and restore it.

### T2 — the token-user guard (Test_Pin_Session_Ceiling.php)
One test, `test_pin_ceiling_web_frontend_other_user_gets_own_unmarked_session` (probe R3 of the #2998 re-derive):
- A PIN session for user A, authenticated as A's PIN access token.
- Then `get_user_data( $b, true )` for another user B with a live web session cookie absent.
- Assert:
  - a non-empty array;
  - its refresh token validates with `jti` ≠ A's parent jti;
  - its claims carry no `amr` = `pin`;
  - B's session entry for that jti has no `auth` = `pin`;
  - A's parent session is still live, with the same entry as before.
- Pick A and B from the class fixtures, for example A = `$this->admin` via `pin_session()` and B = `$this->caller` or a fresh user. Use whatever the fixtures allow, and say which in the report.

### T3 — PIN route, mint failure (Test_Auth_Pin_Route.php)
One test, `test_pin_route_session_mint_failure_answers_500_without_tokens`:
- A correct PIN for the target.
- `wcpos_jwt_refresh_token_before_sign` filtered so `exp` is in the past.
- Dispatch the route the way the file's other tests do.
- Assert:
  - status 500;
  - code `wcpos_pin_session_failed`;
  - `wp_json_encode( $response->get_data() )` contains none of `access_token`, `refresh_token`, `eyJ`;
  - the target's session count (`AuthService::instance()->sessions()->entries( $target_id )`) is unchanged from before the dispatch.
- Remove the filter in `finally`.

### T4 — /pos page with empty credentials, rendered (two tests)
Both tests drive `( new Frontend() )->get_template()` with output buffering and the footer thrower described in Context. Assert on the captured **rendered output**:
- it contains `var initialProps = ` and `"wp_credentials":[]`;
- it contains none of `access_token`, `refresh_token`, `eyJ`.

Clean up in `finally`: remove filters and actions, restore `$_SERVER['HTTPS']`, call `wp_set_current_user( 0 )`, and close the output buffer.

The two tests:
- **T4a**, in Test_Pin_Session_Ceiling.php: `test_pin_ceiling_pos_page_with_revoked_parent_renders_no_tokens`. A PIN bearer whose parent is revoked (as in the P1c test). Also assert that A's session count is unchanged.
- **T4b**, in Test_Frontend.php: `test_get_template_mint_failure_renders_empty_credentials_without_tokens`. An administrator (or a user who passes `can_open_pos`), with no bearer and `wcpos_jwt_refresh_token_before_sign` set to a past `exp`.

### T5 — docblock (Credential_Lockout.php:12-17 only)
Rewrite the class docblock so it is true:
- The account lockout (`reserve_attempt` / `record_failure` / `clear`) covers the POS login page and the manager-approval routes.
- The `*_bucket_*` methods are the atomic counter under it. They are also used by the login page's per-peer rate limit and by the cashier PIN route (`auth/pin`).
- The PIN route counts one bucket per peer and one per cashier, and never touches the account lockout.

Do not name an API version in the route. Check each claim against the code before you write it (grep `Credential_Lockout::` in `includes/`). Change nothing else in the file.

## Do not
- Change any production line other than the T5 docblock.
- Add helpers to production code, new filters or test-only flags in `includes/`.
- Assert that something is absent from code (the repo rule: never add a test that a thing is absent).
- Use `@runInSeparateProcess` unless the plain test cannot work; if you need it, say why in the report.
- Commit `.wp-env.override.json`, scratch files or logs.

## Pre-authorised
- Create `.wp-env.override.json` (untracked) in the worktree with ports **9080/9081** and the WooCommerce 11.3.1 plugin. Copy the shape from `/Users/claude/Projects/woocommerce-pos/.claude/worktrees/rd-2986-redesign/.wp-env.override.json` and change only the ports.
- `wp-env start` with the binary `/Users/claude/.claude/jobs/6aeb525c/tmp/wpenv/node_modules/.bin/wp-env`.
- `composer install` inside `tests-cli` if `vendor/` is missing.
- Apply and restore the mutations below.

## Budget
- Max non-test lines changed: 15
- Max total lines changed: 330

## Acceptance (run each yourself, foreground)
Run each suite as `TEST_SLOT_KIND=php-docker ~/.claude/bin/test-slot-run --wait 540 <script>` with a Bash timeout of 600000. Exit 75 means retry, at most 8 times. Scripts go under `/Users/claude/.claude/jobs/f6a49fe5/tmp/fu2998/`. Pass `--test-suffix .php` for directory runs.

1. Whole files green, pasting PHPUnit's summary line for each: Test_Uninstall.php, Test_Pin_Session_Ceiling.php, Test_Auth_Pin_Route.php, Test_Frontend.php, and any `Test_Credential_Lockout*` file that exists.
2. Each mutation must fail its named test(s). Apply each by hand in `includes/` or `uninstall-functions.php`, run, paste the failing assertion line, then `git checkout -- includes/ uninstall-functions.php`. Never check out `tests/`.
   - M1 (T1): in `woocommerce_pos_uninstall_user_meta()`, add `$preserved[] = $wpdb->esc_like( '_wcpos_pin' ) . '%';` unconditionally before `$where` is built.
   - M2 (T2): in `get_user_data`, drop `&& $user->ID === $this->token_user_id()` from L770.
   - M3 (T3): in V1/Auth.php L329, change `array() === $data` to `false`, so the route answers `rest_ensure_response( array() )`.
   - M4 (T4a): in `get_user_data`, replace `return array();` at L779 (the `$inherited && empty( $session )` branch) with `$inherited = false; $session = array();`, so it falls through to a fresh mint.
   - M5 (T4b): in Frontend.php L83, replace the call with `$auth_service->get_user_data( $user, true ) ?: $auth_service->get_user_data( $user, false );`. Under the filter both calls fail, so M5 may survive. If it does, report it; do not invent another mutation. I will judge it.
3. `vendor/bin/phpcs` on the four test files and on Credential_Lockout.php: clean, or only warnings that the base already had (show the base output if so).

## Commits and report
- One commit, `test(auth): pin PIN uninstall, empty-credential callers and the token-user guard; fix the lockout docblock (#2998)`, with trailers `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>` and `Claude-Session: https://claude.ai/code/session_01RwErEoe7quU5PRrZfUu3Mh`.
- The tree is clean at the end (the override file stays untracked).
- Leave wp-env running.
- The report gives:
  - the head sha;
  - each summary line;
  - each mutation's failing line, or "survived";
  - the phpcs output;
  - which fixtures were A and B;
  - any deviation, with why.

## Stop rule
Stop and report, with no production edits, if:
- any T1-T4 test fails on the unmutated base: that is a production finding;
- a test needs a production seam;
- the budget would be exceeded.
