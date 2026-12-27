#!/usr/bin/env bash
#
# End-to-end test of the wp autoload-audit commands against a real, throwaway
# WordPress install. It CHANGES DATA: never run it against a site you care about.
#
# Environment:
#   WP_PATH        Path of the WordPress install (required).
#   WP_BIN         WP-CLI executable (default: wp).
#   USE_INSTALLED  Set to 1 when the package was installed with `wp package install`;
#                  otherwise command.php from this checkout is loaded with --require.
#
# Requires jq.

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
WP_BIN="${WP_BIN:-wp}"
: "${WP_PATH:?Set WP_PATH to a throwaway WordPress install}"

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

ARGS=(--path="$WP_PATH")
if [[ "${USE_INSTALLED:-0}" != "1" ]]; then
    ARGS+=(--require="$ROOT/command.php")
fi

wpc() { "$WP_BIN" "${ARGS[@]}" "$@"; }

PASS=0
FAIL=0
pass() { PASS=$((PASS + 1)); echo "ok   - $1"; }
fail() { FAIL=$((FAIL + 1)); echo "FAIL - $1"; }

assert_eq() { # name expected actual
    if [[ "$2" == "$3" ]]; then pass "$1"; else fail "$1 (expected '$2', got '$3')"; fi
}
assert_contains() { # name needle haystack
    if [[ "$3" == *"$2"* ]]; then pass "$1"; else fail "$1 ('$2' not found in: $3)"; fi
}
assert_not_contains() { # name needle haystack
    if [[ "$3" != *"$2"* ]]; then pass "$1"; else fail "$1 ('$2' unexpectedly found)"; fi
}
expect_failure() { # name command...
    local name="$1"; shift
    if "$@" >"$WORK/out" 2>&1; then fail "$name (command succeeded)"; else pass "$name"; fi
}

# `wp eval` takes no positional arguments, so the option name travels in the environment.
raw_autoload() { # option
    AAT_OPTION="$1" wpc eval 'global $wpdb; echo (string) $wpdb->get_var($wpdb->prepare(
        "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", getenv("AAT_OPTION")));'
}
is_in_alloptions() { # option
    AAT_OPTION="$1" wpc eval 'echo array_key_exists(getenv("AAT_OPTION"), wp_load_alloptions()) ? "yes" : "no";'
}

WP_VERSION="$(wpc core version)"
HAS_66="$(wpc eval 'echo function_exists("wp_autoload_values_to_autoload") ? 1 : 0;')"
HAS_SETTER="$(wpc eval 'echo function_exists("wp_set_option_autoload") ? 1 : 0;')"
echo "# WordPress $WP_VERSION (6.6 autoload values: $HAS_66, wp_set_option_autoload: $HAS_SETTER)"

# ---------------------------------------------------------------- fixtures
wpc eval '
    foreach (["aat_big", "akismet_aat_data", "aat_small", "aat_auto", "123"] as $name) {
        delete_option($name);
    }
    add_option("aat_big", str_repeat("x", 300000), "", "yes");
    add_option("akismet_aat_data", str_repeat("y", 200000), "", "yes");
    add_option("aat_small", "tiny", "", "yes");
    add_option("123", "numeric name", "", "yes");
    if (function_exists("wp_autoload_values_to_autoload")) {
        // No explicit flag + large value: WordPress 6.6+ stores "auto-off".
        add_option("aat_auto", str_repeat("z", 200000));
    }
'
ORIGINAL_BIG="$(raw_autoload aat_big)"
echo "# aat_big stored with autoload='$ORIGINAL_BIG'"

# ---------------------------------------------------------------- help
HELP="$(wpc help autoload-audit set)"
assert_contains "help is generated from the docblocks" "--autoload=<value>" "$HELP"
assert_contains "command list includes restore" "restore" "$(wpc help autoload-audit)"

# ---------------------------------------------------------------- report
REPORT="$(wpc autoload-audit report --limit=0 --format=json --fields=option_name,size,autoload,owner,transient)"
assert_eq "report lists aat_big with its byte size" "300000" \
    "$(jq -r '.[] | select(.option_name == "aat_big") | .size' <<<"$REPORT")"
assert_eq "report puts the largest option first" "aat_big" "$(jq -r '.[0].option_name' <<<"$REPORT")"
assert_eq "report attributes akismet_* to the bundled, inactive Akismet plugin" "plugin:akismet (inactive)" \
    "$(jq -r '.[] | select(.option_name == "akismet_aat_data") | .owner' <<<"$REPORT")"
assert_eq "report keeps numeric option names" "1" \
    "$(jq '[.[] | select(.option_name == "123")] | length' <<<"$REPORT")"
assert_eq "report marks siteurl as core" "core" \
    "$(jq -r '.[] | select(.option_name == "siteurl") | .owner' <<<"$REPORT")"
if [[ "$HAS_66" == "1" ]]; then
    assert_eq "auto-off option is stored as auto-off" "auto-off" "$(raw_autoload aat_auto)"
    assert_eq "report skips auto-off options" "0" \
        "$(jq '[.[] | select(.option_name == "aat_auto")] | length' <<<"$REPORT")"
fi

TOP2="$(wpc autoload-audit report --limit=2 --format=count)"
assert_eq "--limit caps the number of rows" "2" "$TOP2"

BIGONLY="$(wpc autoload-audit report --limit=0 --min-size=150k --format=json --fields=option_name)"
assert_eq "--min-size filters small options" '["aat_big","akismet_aat_data"]' "$(jq -c '[.[].option_name] | sort' <<<"$BIGONLY")"

CSV="$(wpc autoload-audit report --limit=1 --format=csv)"
assert_eq "CSV output has a header" "option_name,size_human,autoload,owner,confidence" "$(head -n1 <<<"$CSV")"

TABLE="$(wpc autoload-audit report --limit=3)"
assert_contains "table output starts with a summary line" "Site Health threshold" "$TABLE"

OWNERS="$(wpc autoload-audit report --by-owner --format=json --fields=owner,options,size)"
assert_eq "--by-owner sums per owner" "200000" \
    "$(jq -r '.[] | select(.owner == "plugin:akismet (inactive)") | .size' <<<"$OWNERS")"

expect_failure "invalid --min-size is rejected" wpc autoload-audit report --min-size=lots
expect_failure "invalid --fields is rejected" wpc autoload-audit report --fields=option_name,nope
expect_failure "invalid --limit is rejected" wpc autoload-audit report --limit=-3

# ---------------------------------------------------------------- summary
SUMMARY="$(wpc autoload-audit summary --format=json)"
assert_eq "summary uses the default Site Health threshold" "800000" "$(jq -r '.threshold' <<<"$SUMMARY")"
TOTAL="$(jq -r '.total_size' <<<"$SUMMARY")"
EXPECTED_TOTAL="$(wpc eval '
    global $wpdb;
    $values = function_exists("wp_autoload_values_to_autoload") ? wp_autoload_values_to_autoload() : ["yes"];
    $in = implode(",", array_fill(0, count($values), "%s"));
    echo (int) $wpdb->get_var($wpdb->prepare(
        "SELECT SUM(LENGTH(option_value)) FROM {$wpdb->options} WHERE autoload IN ($in)", ...$values));
')"
assert_eq "summary total matches SUM(LENGTH(option_value))" "$EXPECTED_TOTAL" "$TOTAL"
expect_failure "--fail-on-critical exits non-zero above the threshold" \
    wpc autoload-audit summary --threshold=100k --fail-on-critical
assert_eq "--threshold override is reported" "critical" \
    "$(wpc autoload-audit summary --threshold=100k --format=json | jq -r '.status')"
wpc autoload-audit summary --threshold=100M --fail-on-critical >/dev/null && pass "--fail-on-critical passes below the threshold" \
    || fail "--fail-on-critical passes below the threshold"

# ---------------------------------------------------------------- snapshot
SNAP="$WORK/snap.json"
wpc autoload-audit snapshot "$SNAP" >/dev/null
assert_eq "snapshot records the raw value" "$ORIGINAL_BIG" "$(jq -r '.options.aat_big' "$SNAP")"
assert_eq "snapshot records numeric option names" "true" "$(jq '.options | has("123")' "$SNAP")"
assert_eq "snapshot file is private" "600" "$(stat -c '%a' "$SNAP")"
assert_not_contains "snapshot never contains option values" "xxxxxxxxxx" "$(cat "$SNAP")"
expect_failure "snapshot refuses to overwrite without --force" wpc autoload-audit snapshot "$SNAP"
wpc autoload-audit snapshot "$SNAP" --force >/dev/null && pass "snapshot --force overwrites" || fail "snapshot --force overwrites"
STDOUT_SNAP="$(wpc autoload-audit snapshot -)"
assert_eq "snapshot - prints JSON" "wp-autoload-audit/1" "$(jq -r '.format' <<<"$STDOUT_SNAP")"

# ---------------------------------------------------------------- set
OUT="$(wpc autoload-audit set aat_big --autoload=off --dry-run 2>&1)"
assert_contains "set --dry-run explains the change" "Would turn autoload off" "$OUT"
assert_eq "set --dry-run does not write" "$ORIGINAL_BIG" "$(raw_autoload aat_big)"

wpc autoload-audit set aat_big akismet_aat_data --autoload=off >/dev/null
AFTER="$(raw_autoload aat_big)"
if [[ "$AFTER" == "off" || "$AFTER" == "no" ]]; then pass "set writes a not-autoloaded value ($AFTER)"; else fail "set wrote '$AFTER'"; fi
if [[ "$HAS_66" == "1" ]]; then
    assert_eq "WordPress 6.6+ writes 'off' through wp_set_option_autoload()" "off" "$AFTER"
else
    assert_eq "older WordPress writes 'no'" "no" "$AFTER"
fi
assert_eq "option is no longer in wp_load_alloptions()" "no" "$(is_in_alloptions aat_big)"
assert_eq "option value is untouched" "300000" "$(wpc eval 'echo strlen(get_option("aat_big"));')"

OUT="$(wpc autoload-audit set aat_big --autoload=no 2>&1)"
assert_contains "set is a no-op when already off" "already off" "$OUT"

wpc autoload-audit set aat_small --autoload=on >/dev/null
assert_eq "set --autoload=on keeps an autoloaded value as-is" "$(jq -r '.options.aat_small' "$SNAP")" "$(raw_autoload aat_small)"

expect_failure "set fails for a missing option" wpc autoload-audit set aat_does_not_exist --autoload=off
expect_failure "set rejects an invalid value" wpc autoload-audit set aat_big --autoload=maybe
OUT="$(wpc autoload-audit set siteurl --autoload=off --dry-run 2>&1)"
assert_contains "set warns before turning off a core option" "WordPress core option" "$OUT"
assert_eq "core option untouched by dry run" "1" "$(raw_autoload siteurl | grep -cE '^(yes|on|auto|auto-on)$')"

# ---------------------------------------------------------------- restore
OUT="$(wpc autoload-audit restore "$SNAP" --dry-run 2>&1)"
assert_contains "restore --dry-run lists the change" "Would set 'aat_big'" "$OUT"
assert_contains "restore --dry-run summary" "would restore 2" "$OUT"
assert_eq "restore --dry-run does not write" "$AFTER" "$(raw_autoload aat_big)"

wpc eval 'delete_option("aat_small");'
OUT="$(wpc autoload-audit restore "$SNAP" 2>&1)"
assert_contains "restore reports what it did" "Restored 2" "$OUT"
assert_contains "restore reports deleted options as missing" "missing 1" "$OUT"
assert_eq "restore puts back the exact raw value" "$ORIGINAL_BIG" "$(raw_autoload aat_big)"
assert_eq "restored option is autoloaded again" "yes" "$(is_in_alloptions aat_big)"

OUT="$(wpc autoload-audit restore "$SNAP" 2>&1)"
assert_contains "restore twice is a no-op" "Restored 0" "$OUT"

jq '.site_url = "https://other.example.org"' "$SNAP" >"$WORK/other.json"
expect_failure "restore refuses a snapshot from another site" wpc autoload-audit restore "$WORK/other.json"
wpc autoload-audit restore "$WORK/other.json" --force >/dev/null && pass "restore --force accepts another site" \
    || fail "restore --force accepts another site"

echo '{"format":"something-else"}' >"$WORK/bad.json"
expect_failure "restore rejects a foreign JSON file" wpc autoload-audit restore "$WORK/bad.json"
expect_failure "restore fails for a missing file" wpc autoload-audit restore "$WORK/missing.json"

OUT="$(wpc autoload-audit restore - <"$SNAP" 2>&1)"
assert_contains "restore - reads STDIN" "Restored 0" "$OUT"

# ---------------------------------------------------------------- cleanup
wpc eval 'foreach (["aat_big", "akismet_aat_data", "aat_small", "aat_auto", "123"] as $n) { delete_option($n); }'

echo "# $PASS passed, $FAIL failed"
[[ "$FAIL" -eq 0 ]]
