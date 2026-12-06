#!/usr/bin/env bash
# test-sync-tested-up-to.sh — Tests for sync-tested-up-to.sh against fixtures,
# plus wiring checks that the update-test-matrix workflow actually runs it.

set -euo pipefail

SCRIPT_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
SYNC_SCRIPT="$SCRIPT_DIR/sync-tested-up-to.sh"
WORKFLOW_FILE="$SCRIPT_DIR/../workflows/update-test-matrix.yml"

fail() {
  echo "FAIL: $*" >&2
  exit 1
}

[[ -f "$SYNC_SCRIPT" ]] || fail "sync script not found: $SYNC_SCRIPT"
[[ -x "$SYNC_SCRIPT" ]] || fail "sync script is not executable: $SYNC_SCRIPT"

TMP_DIR=$(mktemp -d)
trap 'rm -rf "$TMP_DIR"' EXIT

# ---------------------------------------------------------------------------
# Fixtures
# ---------------------------------------------------------------------------
cat > "$TMP_DIR/matrix.json" <<'EOF'
{
  "wordpress": { "minimum": "7.0.4", "stable": "7.2.1" },
  "woocommerce": { "minimum": "10.9.4", "stable": "11.1.0" }
}
EOF

cat > "$TMP_DIR/readme.txt" <<'EOF'
=== WCPOS - Point of Sale (POS) plugin for WooCommerce ===
Requires at least: 5.6
Tested up to: 7.0
Stable tag: 1.9.17
EOF

cat > "$TMP_DIR/woocommerce-pos.php" <<'EOF'
<?php
/**
 * Plugin Name:       WCPOS – Point of Sale for WooCommerce
 * Requires at least: 5.6
 * Tested up to:      7.0
 * Requires PHP:      7.4
 * WC tested up to:   10.8.0
 * WC requires at least: 9.0
 */
EOF

cat > "$TMP_DIR/.wp-env.json" <<'EOF'
{
  "core": null,
  "plugins": [
    "https://downloads.wordpress.org/plugin/woocommerce.10.4.3.zip",
    "."
  ]
}
EOF

# ---------------------------------------------------------------------------
# Run the sync
# ---------------------------------------------------------------------------
(cd "$TMP_DIR" && "$SYNC_SCRIPT" matrix.json)

# Local wp-env WooCommerce is the matrix minimum, not the stable
grep -Fq '"https://downloads.wordpress.org/plugin/woocommerce.10.9.4.zip",' "$TMP_DIR/.wp-env.json" \
  || fail ".wp-env.json WooCommerce not synced to the matrix minimum: $(grep woocommerce "$TMP_DIR/.wp-env.json")"
grep -Fqx '    "."' "$TMP_DIR/.wp-env.json" \
  || fail ".wp-env.json plugin entries other than WooCommerce were modified"

# WP "Tested up to" is major.minor only (7.2.1 -> 7.2), alignment preserved
grep -Fqx 'Tested up to: 7.2' "$TMP_DIR/readme.txt" \
  || fail "readme.txt Tested up to not synced to major.minor: $(grep 'Tested up to' "$TMP_DIR/readme.txt")"
grep -Fqx ' * Tested up to:      7.2' "$TMP_DIR/woocommerce-pos.php" \
  || fail "plugin Tested up to not synced with alignment preserved: $(grep 'Tested up to' "$TMP_DIR/woocommerce-pos.php")"

# WC "tested up to" carries the full stable version
grep -Fqx ' * WC tested up to:   11.1.0' "$TMP_DIR/woocommerce-pos.php" \
  || fail "plugin WC tested up to not synced: $(grep 'WC tested' "$TMP_DIR/woocommerce-pos.php")"

# Support floors are product claims, not test claims — must never be rewritten
grep -Fqx 'Requires at least: 5.6' "$TMP_DIR/readme.txt" \
  || fail "readme.txt Requires at least was modified"
grep -Fqx ' * Requires at least: 5.6' "$TMP_DIR/woocommerce-pos.php" \
  || fail "plugin Requires at least was modified"
grep -Fqx ' * WC requires at least: 9.0' "$TMP_DIR/woocommerce-pos.php" \
  || fail "plugin WC requires at least was modified"
grep -Fqx 'Stable tag: 1.9.17' "$TMP_DIR/readme.txt" \
  || fail "readme.txt Stable tag was modified"

# ---------------------------------------------------------------------------
# Idempotency: second run changes nothing and reports nothing
# ---------------------------------------------------------------------------
SECOND_RUN=$(cd "$TMP_DIR" && "$SYNC_SCRIPT" matrix.json)
[[ -z "$SECOND_RUN" ]] || fail "second run was not a no-op: $SECOND_RUN"

# ---------------------------------------------------------------------------
# Pro plugin file variant (no readme.txt, different filename)
# ---------------------------------------------------------------------------
PRO_DIR="$TMP_DIR/pro"
mkdir "$PRO_DIR"
cp "$TMP_DIR/matrix.json" "$PRO_DIR/matrix.json"
cat > "$PRO_DIR/woocommerce-pos-pro.php" <<'EOF'
<?php
/**
 * Plugin Name: WCPOS Pro – Point of Sale for WooCommerce
 * Tested up to:      6.9
 * WC tested up to:   10.0
 */
EOF
(cd "$PRO_DIR" && "$SYNC_SCRIPT" matrix.json)
grep -Fqx ' * Tested up to:      7.2' "$PRO_DIR/woocommerce-pos-pro.php" \
  || fail "pro plugin Tested up to not synced"
grep -Fqx ' * WC tested up to:   11.1.0' "$PRO_DIR/woocommerce-pos-pro.php" \
  || fail "pro plugin WC tested up to not synced"

# ---------------------------------------------------------------------------
# Malformed existing values are healed, not silently skipped
# ---------------------------------------------------------------------------
HEAL_DIR="$TMP_DIR/heal"
mkdir "$HEAL_DIR"
cp "$TMP_DIR/matrix.json" "$HEAL_DIR/matrix.json"
cat > "$HEAL_DIR/readme.txt" <<'EOF'
=== Fixture ===
Tested up to:
EOF
cat > "$HEAL_DIR/woocommerce-pos.php" <<'EOF'
<?php
/**
 * Tested up to:      7.0 (unverified)
 * WC tested up to:   n/a
 */
EOF
(cd "$HEAL_DIR" && "$SYNC_SCRIPT" matrix.json)
grep -qE '^Tested up to:[[:space:]]*7\.2$' "$HEAL_DIR/readme.txt" \
  || fail "empty readme.txt value was not healed: $(grep 'Tested up to' "$HEAL_DIR/readme.txt")"
grep -Fqx ' * Tested up to:      7.2' "$HEAL_DIR/woocommerce-pos.php" \
  || fail "suffixed plugin value was not healed: $(grep 'Tested up to' "$HEAL_DIR/woocommerce-pos.php")"
grep -Fqx ' * WC tested up to:   11.1.0' "$HEAL_DIR/woocommerce-pos.php" \
  || fail "non-numeric WC value was not healed: $(grep 'WC tested' "$HEAL_DIR/woocommerce-pos.php")"

# ---------------------------------------------------------------------------
# A header already above the pinned stable (trailing space included) is never
# lowered; a lower one is raised
# ---------------------------------------------------------------------------
AHEAD_DIR="$TMP_DIR/ahead"
mkdir "$AHEAD_DIR"
cp "$TMP_DIR/matrix.json" "$AHEAD_DIR/matrix.json"
cat > "$AHEAD_DIR/readme.txt" <<'FIXTURE'
=== Fixture ===
Tested up to: 7.10 
FIXTURE
cat > "$AHEAD_DIR/woocommerce-pos.php" <<'FIXTURE'
<?php
/**
 * Tested up to:      7.10
 * WC tested up to:   10.8.0
 */
FIXTURE
(cd "$AHEAD_DIR" && "$SYNC_SCRIPT" matrix.json)
grep -Fqx 'Tested up to: 7.10 ' "$AHEAD_DIR/readme.txt" \
  || fail "readme.txt Tested up to above the stable was lowered: $(grep 'Tested up to' "$AHEAD_DIR/readme.txt")"
grep -Fqx ' * Tested up to:      7.10' "$AHEAD_DIR/woocommerce-pos.php" \
  || fail "plugin Tested up to above the stable was lowered: $(grep 'Tested up to' "$AHEAD_DIR/woocommerce-pos.php")"
grep -Fqx ' * WC tested up to:   11.1.0' "$AHEAD_DIR/woocommerce-pos.php" \
  || fail "plugin WC tested up to below the stable was not raised: $(grep 'WC tested' "$AHEAD_DIR/woocommerce-pos.php")"

# ---------------------------------------------------------------------------
# A targeted file missing the header line must fail loudly, not no-op
# ---------------------------------------------------------------------------
MISSING_DIR="$TMP_DIR/missing"
mkdir "$MISSING_DIR"
cp "$TMP_DIR/matrix.json" "$MISSING_DIR/matrix.json"
cat > "$MISSING_DIR/woocommerce-pos.php" <<'EOF'
<?php
/**
 * Plugin Name: Fixture without tested-up-to headers
 */
EOF
if (cd "$MISSING_DIR" && "$SYNC_SCRIPT" matrix.json 2>/dev/null); then
  fail "sync script silently accepted a plugin file with no tested-up-to header"
fi

# A .wp-env.json without a WooCommerce release zip must fail loudly, not no-op
WPENV_DIR="$TMP_DIR/wpenv"
mkdir "$WPENV_DIR"
cp "$TMP_DIR/matrix.json" "$WPENV_DIR/matrix.json"
echo '{ "plugins": [ "." ] }' > "$WPENV_DIR/.wp-env.json"
if (cd "$WPENV_DIR" && "$SYNC_SCRIPT" matrix.json 2>/dev/null); then
  fail "sync script silently accepted a .wp-env.json with no WooCommerce zip"
fi

# ---------------------------------------------------------------------------
# Invalid matrix input must fail loudly
# ---------------------------------------------------------------------------
echo '{"wordpress":{"stable":""},"woocommerce":{"stable":"11.1.0"}}' > "$TMP_DIR/bad.json"
if (cd "$TMP_DIR" && "$SYNC_SCRIPT" bad.json 2>/dev/null); then
  fail "sync script accepted an empty wordpress.stable"
fi

# ---------------------------------------------------------------------------
# Workflow wiring: update-test-matrix must run the sync and gate the PR on it
# ---------------------------------------------------------------------------
[[ -f "$WORKFLOW_FILE" ]] || fail "workflow file not found: $WORKFLOW_FILE"
grep -Fq 'sync-tested-up-to.sh' "$WORKFLOW_FILE" \
  || fail "update-test-matrix workflow does not run sync-tested-up-to.sh"
grep -Fq 'steps.headers.outputs.changed' "$WORKFLOW_FILE" \
  || fail "update-test-matrix workflow does not gate the PR on header changes"

echo "sync-tested-up-to checks passed"
