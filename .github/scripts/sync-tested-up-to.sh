#!/usr/bin/env bash
# sync-tested-up-to.sh — Syncs the "Tested up to" and "WC tested up to" plugin
# headers up to the pinned stable versions in test-matrix.json, so the versions we
# advertise never drift behind the versions CI actually tests (a header already
# above the stable is kept, never lowered), and pins the local
# wp-env WooCommerce to the matrix minimum, so a local run never tests below CI's floor.
#
# Usage: ./sync-tested-up-to.sh [path-to-test-matrix.json]
# Rewrites, when present in the current directory (idempotent, preserves alignment):
#   readme.txt                "Tested up to: <WP major.minor>"
#   woocommerce-pos.php       " * Tested up to:      <WP major.minor>"
#   woocommerce-pos-pro.php   " * WC tested up to:   <WC stable>"
#   .wp-env.json              WooCommerce release zip -> <WC minimum>
# Stdout: one line per file updated; exit 1 only on invalid input.

set -euo pipefail

MATRIX_FILE="${1:-.github/test-matrix.json}"

if [[ ! -f "$MATRIX_FILE" ]]; then
  echo "::error::Matrix file not found: $MATRIX_FILE" >&2
  exit 1
fi

for cmd in jq sed; do
  if ! command -v "$cmd" &>/dev/null; then
    echo "::error::Required command not found: $cmd" >&2
    exit 1
  fi
done

WP_STABLE=$(jq -r '.wordpress.stable // ""' "$MATRIX_FILE")
WC_STABLE=$(jq -r '.woocommerce.stable // ""' "$MATRIX_FILE")

for pair in "wordpress.stable:$WP_STABLE" "woocommerce.stable:$WC_STABLE"; do
  name="${pair%%:*}"
  value="${pair#*:}"
  if [[ -z "$value" ]] || ! echo "$value" | grep -qE '^[0-9]+\.[0-9]+(\.[0-9]+)?$'; then
    echo "::error::$name in $MATRIX_FILE is empty or not a valid version: '$value'" >&2
    exit 1
  fi
done

# wp.org convention: "Tested up to" carries major.minor only, never the patch.
WP_TESTED=$(echo "$WP_STABLE" | cut -d. -f1,2)

# Rewrite the value after a header label, preserving the label's exact
# spacing/alignment. Case-sensitive, so "Tested up to" never matches
# "WC tested up to". Portable across BSD and GNU sed (no -i).
#
# Replaces everything after the label, so malformed, suffixed, or empty
# values are healed rather than silently left in place. Fails loudly when
# a targeted file is missing the header line entirely, or the expected
# value did not land — a silent no-op here would let drift persist while
# the scheduled workflow stays green.
sync_header() {
  local file="$1"
  local pattern="$2"
  local value="$3"

  [[ -f "$file" ]] || return 0

  if ! grep -qE "^${pattern}" "$file"; then
    echo "::error::$file has no header line matching '^${pattern}' — cannot sync" >&2
    return 1
  fi

  # Never lower an advertised version: a header already above the pinned stable
  # (raised by hand for a release CI does not pin yet) is kept as it is.
  local current
  current=$(sed -nE "s/^${pattern}[[:space:]]*//p" "$file" | head -n 1 | sed -E "s/[[:space:]]+$//")
  if [[ "$current" =~ ^[0-9]+(\.[0-9]+)*$ && "$current" != "$value" \
    && "$(printf '%s\n%s\n' "$value" "$current" | sort -V | tail -n 1)" == "$current" ]]; then
    return 0
  fi

  local tmp
  tmp=$(mktemp)
  sed -E "s/^(${pattern}[[:space:]]*).*$/\1${value}/" "$file" > "$tmp"
  if grep -E "^${pattern}" "$tmp" | grep -qvF "$value"; then
    rm -f "$tmp"
    echo "::error::$file: failed to sync header '^${pattern}' to '${value}'" >&2
    return 1
  fi
  if ! cmp -s "$file" "$tmp"; then
    mv "$tmp" "$file"
    echo "Updated $file -> ${value}"
  else
    rm -f "$tmp"
  fi
}

# readme.txt (wp.org readme header)
sync_header "readme.txt" "Tested up to:" "$WP_TESTED"

# Plugin main file headers (free and Pro)
for plugin_file in woocommerce-pos.php woocommerce-pos-pro.php; do
  sync_header "$plugin_file" "[[:space:]]*\* Tested up to:" "$WP_TESTED"
  sync_header "$plugin_file" "[[:space:]]*\* WC tested up to:" "$WC_STABLE"
done

# Local wp-env: the WooCommerce release zip is the matrix minimum.
if [[ -f .wp-env.json ]]; then
  WC_MINIMUM=$(jq -r '.woocommerce.minimum // ""' "$MATRIX_FILE")
  if [[ -z "$WC_MINIMUM" ]] || ! echo "$WC_MINIMUM" | grep -qE '^[0-9]+\.[0-9]+(\.[0-9]+)?$'; then
    echo "::error::woocommerce.minimum in $MATRIX_FILE is empty or not a valid version: '$WC_MINIMUM'" >&2
    exit 1
  fi
  WC_ZIP_PATTERN='downloads\.wordpress\.org/plugin/woocommerce\.[^"]*\.zip'
  if ! grep -qE "$WC_ZIP_PATTERN" .wp-env.json; then
    echo "::error::.wp-env.json has no WooCommerce release zip — cannot sync" >&2
    exit 1
  fi
  tmp=$(mktemp)
  sed -E "s#${WC_ZIP_PATTERN}#downloads.wordpress.org/plugin/woocommerce.${WC_MINIMUM}.zip#" .wp-env.json > "$tmp"
  if ! cmp -s .wp-env.json "$tmp"; then
    mv "$tmp" .wp-env.json
    echo "Updated .wp-env.json -> WooCommerce ${WC_MINIMUM}"
  else
    rm -f "$tmp"
  fi
fi
