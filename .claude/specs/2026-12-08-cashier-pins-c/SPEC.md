# Spec 634-C: PIN verify route and `pin_verifier` in the login payload (woocommerce-pos, lane `next`, roadmap#634)

Read these first, in this order:
- `/Users/claude/.claude/jobs/6aeb525c/tmp/perm/impl-common.md`, the ground rules (binding);
- `/Users/claude/agent/handoff/perm-634-contract/DESIGN.md`, the settled design; its "Contract with the app" §1–§2 is the contract this spec builds, word for word;
- `/Users/claude/agent/handoff/perm-634-contract/VERIFIER.md`, the verifier format and the desk's conditions 1–5;
- `/Users/claude/agent/handoff/perm-634-map/MAP.md` §2 (auth) and §6.

Branch: `feat/634-pin-route`, cut from `feat/634-pin-service` (spec B), with `feat/634-pin-store-values` (spec A) merged in. Your launcher names the two SHAs. Copy this file into `.claude/specs/2026-12-08-cashier-pins-c/SPEC.md` as the first commit after the merge. wp-env ports: 8954/8955, set as in spec A.

## Goal

- A signed-in till can hand over to, or unlock for, another cashier of the same store by PIN. `POST /wcpos/v1/auth/pin` with `{user_id, pin}` answers the same payload as login, so a new session for that cashier.
- Every login and token payload built by `Auth::get_user_data()` carries `pin_verifier` (the record's public verifier, or `null`), so the app can unlock offline.

## Stakes

This is **High**: it mints a session for a user other than the caller. The failures that matter:
- the route works without an authenticated POS caller (desk condition 1);
- it works across stores (condition 1);
- it is not rate-limited, or the per-cashier lock can be dodged by changing peers (condition 1);
- the verifier reaches anyone but that cashier, or is logged (condition 2);
- the route says which check refused a target (user enumeration);
- the PIN is logged.

## In scope

- `includes/API/V1/Auth.php`: register the route, the handler and its permission callback. Classify it like the other non-public auth routes: not in `public`. Check `wcpos_route_classifications()` and the route walk for what a new route needs.
- `includes/Services/Auth.php`: in `get_user_data()` only, add the `pin_verifier` key.
- `includes/Services/Cashier_Pin.php`: at most one small helper, if the route needs it, for example `store_has_pins(Store)`. No change to the record or the hashing.
- `includes/Services/Credential_Lockout.php`: docblock only, if spec B's wording needs the bucket names.
- Tests (new):
  - `tests/includes/API/Test_Auth_Pin_Route.php`
  - `tests/includes/Services/Test_Auth_Pin_Verifier.php`, or a section in the existing `Test_Auth*` file for `get_user_data`; follow the repo's layout.
- Any route-walk or route-classification test that lists every route: the new route's entry only.
- `.claude/specs/2026-12-08-cashier-pins-c/SPEC.md` (new)

## Out of scope

- The store values and the settings screen (spec A).
- The record, the profile field and the stamp (spec B).
- `Withheld_Fields`.
- Session revocation.
- Any roster or list-of-cashiers route.
- Pro.
- Lockfiles and CI.

## Route behaviour (exactly DESIGN.md §2; restated so you need not guess)

`POST /wcpos/v1/auth/pin`, args `user_id` (integer, required, >0) and `pin` (string, required; no sanitising beyond `is_string`, and never trim it). Store: `Sync\Store_Scope::resolve($request)`; `null` means the Free store. Find how other routes turn the id into a Store object and reuse that.

Checks in this order. Refusals at steps 1–5 count no attempt.

1. **Caller.** Authenticated, and `Cashier::instance()->can_open_pos($caller)`. Otherwise the same status and code the other guarded auth routes give (read `check_session_permissions`), so 401 unauthenticated, 403 otherwise.
2. **Feature.** The store's `get_cashier_pins()` (spec A) is true. Otherwise 403 `wcpos_pin_disabled`.
3. **Target.** The user exists, `can_open_pos($target)`, `has_store_access($target, $store_id)` and `has_store_access($caller, $store_id)`. Any failure gives 403 `wcpos_pin_forbidden`, with one message for all four.
4. `Cashier_Pin::has_pin($target_id)`. Otherwise 409 `wcpos_pin_not_set`.
5. `Cashier_Pin::is_valid_format($pin)`. Otherwise 400 `wcpos_pin_invalid`.
6. **Reserve three buckets, in this order:**
   - peer: `Credential_Lockout::reserve_bucket_attempt(md5('peer:'.Credential_Lockout::client_ip()), 10, 900)`. This is the same bucket string as `Templates\Auth::ip_bucket()`, on purpose: a peer guessing PINs and passwords shares one budget;
   - per-cashier: `reserve_bucket_attempt(md5('pin:'.$target_id), 10, 900)`;
   - account: `Credential_Lockout::reserve_attempt($target->user_login)`.
   - If any returns null, release the ones already reserved and return 429 `wcpos_pin_locked`.
   - Name the constants in the class, with a comment citing DESIGN.md Q-B4.
7. **Wrong PIN.**
   - `Credential_Lockout::record_failure($target->user_login)`;
   - `record_bucket_failure(<peer>, 900)`;
   - `record_bucket_failure(<per-cashier>, 900)`;
   - then 403 `wcpos_pin_refused`.
   - Follow the `Templates/Auth.php` login handler for what to release on failure; if it releases nothing, neither do you.
8. **Right PIN.**
   - `Credential_Lockout::clear($target->user_login)`;
   - release the peer and the per-cashier reservations;
   - return 200 `AuthService::instance()->get_user_data($target, false)`.
   - If that returns `array()`, return 500 `wcpos_pin_session_failed`.
   - Pass `is_web_frontend = false` always: the browser's web-session cookie belongs to the WordPress-logged-in user, and a PIN handover must not rebind it. Say so in a comment.

Every error is a `WP_Error` with `array('status' => N)`. No response or log line contains the PIN, the salt, the hash or the raw record.

Log one line per outcome through `Logger`: caller id, target id, store id and outcome code. Never the PIN.

## `pin_verifier` in `get_user_data()`

- The key is always present.
- It is `Cashier_Pin::verifier($user->ID)` when that is non-null **and** at least one store in `Cashier::instance()->get_accessible_stores($user)` has `get_cashier_pins()` true.
- Otherwise it is `null`.
- Use `array_key_exists`-safe placement next to `capabilities`.

## Tests (write first, see each fail)

### Test_Auth_Pin_Route

Fixtures: two cashiers, A (caller) and B (target), both with POS access, and B's PIN set to `'2468'` via `Cashier_Pin::set`. Turn the feature on through the store's settings (spec A's key `till_cashier_pins`). Sign A in with a token, using the suite's existing helper for a token request.

1. `test_pin_route_right_pin_returns_target_session`:
   - 200;
   - `id === B`;
   - an `access_token` that authenticates as B;
   - `pin_verifier` present with `alg === 'pbkdf2-sha256'`;
   - the response JSON contains neither `'2468'` nor the stored `hash`.
2. `test_pin_route_requires_authenticated_pos_caller` (condition 1):
   - no auth: 401;
   - a caller without POS access: 403;
   - no attempt is counted (B's per-cashier bucket is still empty).
3. `test_pin_route_refuses_when_feature_off`: 403 `wcpos_pin_disabled`, no attempt counted.
4. `test_pin_route_refuses_target_without_store_access_with_one_code` (condition 1):
   - filter `wcpos_cashier_accessible_stores` so B has no access to the store: 403 `wcpos_pin_forbidden`;
   - target without POS access: the same code;
   - unknown user id: the same code;
   - caller without access to the store: the same code;
   - assert the four messages are identical.
5. `test_pin_route_not_set_is_409_and_counts_nothing`
6. `test_pin_route_invalid_format_is_400` (`'12'`, `'1234567'`, `'12a4'`, `' 2468'`)
7. `test_pin_route_wrong_pin_is_refused_and_counts`: 403 `wcpos_pin_refused`; the per-cashier bucket shows one failure.
8. `test_pin_route_locks_per_cashier_across_peers` (condition 1, the lock is per cashier):
   - make 10 wrong attempts, changing `REMOTE_ADDR` (or whatever `Credential_Lockout::client_ip()` reads) between each, so the peer bucket never fills;
   - the 11th attempt, from a new peer **with the right PIN**, is 429 `wcpos_pin_locked`.
9. `test_pin_route_locks_per_peer`: 10 wrong attempts from one peer, spread across two targets; the next attempt for either target from that peer is 429.
10. `test_pin_route_right_pin_clears_account_lockout`: after 2 wrong attempts and then the right one, the account bucket is cleared.

### get_user_data

11. `test_user_data_pin_verifier_null_without_pin_or_feature`:
    - feature on and no PIN: null;
    - PIN set and feature off: null;
    - the key is present in both cases.
12. `test_user_data_pin_verifier_matches_record_when_feature_on`: equals `Cashier_Pin::verifier(B)`.
13. `test_pin_verifier_only_in_own_payload` (condition 2): A's `get_user_data(A)` carries A's verifier or null, never B's salt or hash, while B has a PIN and A does not.

## Mutations (apply each, show the failing test, revert)

- M1: drop the caller `has_store_access` check. Test 4 must fail.
- M2: drop the per-cashier bucket (reserve and record). Test 8 must fail.
- M3: return the code `wcpos_pin_target_no_access` for the store-access branch only. Test 4 must fail.
- M4: `pin_verifier` ignores the feature flag. Test 11 must fail.
- M5: count an attempt before step 4 (move the reservation up). Test 5 must fail.

## Acceptance

- The named tests, via `test-slot-run` with `--filter`, on posts storage; HPOS does not matter for this route.
- Spec B's and spec A's tests still pass on this branch: one filtered run each, `Test_Cashier_Pin|Test_User_Profile_Pin|Test_Pin_Exposure|Test_Permissions_Stamp|Test_Checkout_Section|Test_Store_Abstract`.
- Any route-walk test that enumerates routes: run it.
- `vendor/bin/phpcs` on the changed PHP files, inside tests-cli.
- Line budget: at most 250 added production lines. Stop and report if exceeded.

## Do not

- Store, echo or log the PIN.
- Mint a session anywhere except step 8.
- Add a route that lists cashiers.
- Add an option, table or meta.
- Touch the web-session cookie.
- Push, open a PR or comment.
