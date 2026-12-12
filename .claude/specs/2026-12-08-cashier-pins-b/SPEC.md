# Spec 634-B: PIN storage, WP Admin profile field, stamp (woocommerce-pos, lane `next`, roadmap#634)

Read these first, in this order:
- `/Users/claude/.claude/jobs/6aeb525c/tmp/perm/impl-common.md`, the ground rules (binding);
- `/Users/claude/agent/handoff/perm-634-contract/DESIGN.md`, the settled design and the exact data and service API;
- `/Users/claude/agent/handoff/perm-634-contract/VERIFIER.md`, the verifier format and the desk's conditions;
- `/Users/claude/agent/handoff/perm-634-map/MAP.md` §4–§5.

Branch: `feat/634-pin-service` from `origin/next`. Copy this file into `.claude/specs/2026-12-08-cashier-pins-b/SPEC.md` as the first commit. wp-env ports: 8952/8953, set the same way as spec A.

## Goal

- An administrator can set, replace or clear a 4–6 digit PIN on a POS user's WP Admin profile.
- The PIN is stored only as the `_wcpos_pin` record from DESIGN.md and is never shown again.
- The signed-in user's permissions stamp moves when their PIN changes.
- The record never leaves the server in any response, and no request can write it except the profile save.

## Stakes

Auth-adjacent, so **High** tier. The failures that matter:
- a non-admin sets someone's PIN;
- the PIN or the record leaks in a response or a log;
- a forged meta write becomes a working PIN.

Concurrency between two admins saving the same profile is accepted (last write wins).

## In scope

- `includes/Services/Cashier_Pin.php` (new), the service exactly as in DESIGN.md.
- `includes/Admin/User_Profile_Pin.php` (new), the profile field and save handler, registered only in admin:
  - `show_user_profile`, `edit_user_profile`, `personal_options_update`, `edit_user_profile_update`.
  - Register it where the other admin-only services are registered. Find the place: `includes/Admin.php`, `Init.php` or `Service_Groups.php`. Minimise the admin hook footprint per CLAUDE.md: register only on `profile.php` and `user-edit.php` loads (`load-profile.php`, `load-user-edit.php`) or equivalent.
- `includes/Services/Permissions_Stamp.php`: add a `'pin' => Cashier_Pin::state_token( $user->ID )` part. Update the comment there that says a later slice adds it.
- `includes/API/V1/Traits/WCPOS_REST_API.php`: in `wcpos_sanitize_meta_data_param`, drop any entry whose key is `_wcpos_pin`, case-insensitive. This is a few lines, with a comment saying why.
- `includes/Services/Credential_Lockout.php`: docblock only. Name the PIN route (`/wcpos/v1/auth/pin`, spec C) as the third caller.
- Wherever the existing service-registration list for admin lives, only the line that registers the new admin class.
- Tests (new):
  - `tests/includes/Services/Test_Cashier_Pin.php`
  - `tests/includes/Admin/Test_User_Profile_Pin.php` (or the existing admin test dir naming)
  - `tests/includes/API/Test_Pin_Exposure.php`
- `tests/includes/Services/Test_Permissions_Stamp.php`
- `.claude/specs/2026-12-08-cashier-pins-b/SPEC.md` (new)

## Out of scope

- Store values (spec A).
- The verify route and the login payload (spec C).
- `Auth.php`.
- `Withheld_Fields.php`: do not add the key there.
- Any revocation of sessions on a PIN change.
- Lockfiles and CI.

## Profile field behaviour

- **Shown** only when the viewer passes the save gate and the target `Cashier::can_open_pos()`. The gate is `current_user_can('edit_user', $target_id) && current_user_can('manage_woocommerce_pos')`.
- **Section** "WCPOS cashier PIN":
  - a `type="password"` input with `inputmode="numeric"`, `autocomplete="new-password"`, `pattern="[0-9]{4,6}"` and `maxlength="6"`, blank by default;
  - when a PIN is set, the text "A PIN is set (since <date>)."; else "No PIN set.";
  - a "Remove PIN" checkbox when one is set;
  - help, one line: "4 to 6 digits. Used to take over or unlock a shared till. It is never shown again."
  - All strings are translatable with the `woocommerce-pos` text domain.
- **Save:**
  - Rely on WP's own `update-user_<id>` nonce, already checked on these hooks. Re-check the gate in the handler.
  - Blank input leaves the PIN unchanged.
  - With the checkbox ticked, `clear`.
  - A valid PIN calls `set`.
  - An invalid non-blank value adds an error through `user_profile_update_errors` ("The PIN must be 4 to 6 digits.") and changes nothing. Hook `user_profile_update_errors` for that, so validation happens before the save, and do the write on the update hooks only when valid.
  - The value is never echoed back into the form.

## Tests (write first, see each fail)

### Test_Cashier_Pin

- `test_cashier_pin_set_then_verify_accepts_right_pin_and_rejects_wrong`
- `test_cashier_pin_rejects_bad_format` (3 digits, 7 digits, letters, ' 1234', '12 34')
- `test_cashier_pin_verifier_matches_hash_pbkdf2_reference`: recompute the verifier with `hash_pbkdf2` from the returned salt and iterations and compare it. Assert `alg === 'pbkdf2-sha256'`, `iterations === 100000`, a 16-byte salt and a 32-byte hash.
- `test_cashier_pin_set_rotates_salt`: same PIN twice gives a different salt and a different state token.
- `test_cashier_pin_tampered_record_reads_as_no_pin`:
  - edit `hash` in the meta directly: `has_pin` is false, `verify` is false, `verifier` is null;
  - a record written without a mac behaves the same.
- `test_cashier_pin_clear_removes_record`
- `test_cashier_pin_never_logs_pin`: capture the Logger output and assert the PIN digits string is absent. Use the repo's existing Logger test seam; find it.

### Test_User_Profile_Pin

- Admin sets a cashier's PIN through the save handler: verify succeeds.
- A shop manager, and a cashier holding `edit_users`, are refused: nothing written. Desk condition 1.
- Blank input leaves the PIN unchanged.
- "Remove PIN" clears it.
- An invalid value produces the error and writes nothing.
- The field does not render for a target without POS access.

### Test_Pin_Exposure (desk condition 2)

With a PIN set on a cashier:
- `_wcpos_pin` and the salt or hash values are absent from:
  - `wc/v3/customers/<id>` as admin;
  - `wcpos/v1/customers/<id>` as admin;
  - `wp/v2/users/<id>?context=edit` as admin;
  - the WCPOS customers collection;
  - `Cashier::get_cashier_data()` output.
- A WCPOS customer update with `meta_data: [{key:'_wcpos_pin', value:{...}}]` leaves the stored record unchanged, and `verify` with the old PIN still succeeds.

### Test_Permissions_Stamp

- Setting, changing and clearing the signed-in user's PIN each move their stamp.
- Another user's PIN change does not move it.

## Mutations (apply each, show the failing test, revert)

- M1: the gate checks `edit_user` only. The shop-manager or cashier refusal must fail.
- M2: drop the mac check in `has_pin` or `verify`. The tamper test must fail.
- M3: remove the `_wcpos_pin` strip from `wcpos_sanitize_meta_data_param`. The exposure write test must fail. If it does not fail because WooCommerce already refuses the key on WC 11.3.1, report that, keep the strip, and say so.
- M4: drop the `pin` part from the stamp. The stamp tests must fail.
- M5: `verify` uses `===` instead of `hash_equals`. No test can catch this; note it as review-only and do not write a test for it.

## Acceptance

- The named tests, via test-slot-run with filters.
- phpcs on the changed files.
- Line budget: at most 400 added production lines.

## Do not

- Store or log the PIN anywhere.
- Register `_wcpos_pin` with `register_meta`.
- Add a new option or table.
- Revoke sessions.
- Touch `Auth.php`.
- Push, open a PR or comment.
