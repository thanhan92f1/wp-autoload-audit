# wp-autoload-audit

[![CI](https://github.com/thanhan92f1/wp-autoload-audit/actions/workflows/ci.yml/badge.svg)](https://github.com/thanhan92f1/wp-autoload-audit/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

A WP-CLI package that tells you **what is bloating your autoloaded options, who
probably owns it, and lets you change autoload safely with a rollback file.**

```console
$ wp autoload-audit report --limit=5
Autoloaded options: 612, total 1.4 MB = 183.2% of the 781.3 KB Site Health threshold (critical).
+---------------------------+------------+----------+---------------------------------+------------+
| option_name               | size_human | autoload | owner                           | confidence |
+---------------------------+------------+----------+---------------------------------+------------+
| some_builder_css_cache    | 512.4 KB   | yes      | plugin:some-builder (inactive)  | high       |
| rewrite_rules             | 96.1 KB    | auto-on  | core                            | high       |
| legacy_stats_buffer       | 88.0 KB    | yes      | unknown                         |            |
| _transient_feed_1a2b3c    | 61.7 KB    | yes      | core                            | medium     |
| seo_tool_titles           | 30.2 KB    | on       | plugin:seo-tool                 | high       |
+---------------------------+------------+----------+---------------------------------+------------+
```

## Why

Since WordPress 6.6, Site Health reports a critical issue,
*"Autoloaded options could affect performance"*, when the autoloaded rows of
`wp_options` add up to 800 KB or more. Every autoloaded row is read on every
request, so a few oversized rows (often left behind by plugins that are no
longer active, or not even installed) can slow down a whole site.

The warning tells you the total, but not:

* which rows are the big ones,
* which plugin or theme created them (option names are not namespaced),
* how to flip `autoload` safely without hand-written SQL, and how to undo it.

These questions come up constantly, for example:

* WordPress.org support: ["Your site has 880 autoloaded options (size: 6 MB)…"](https://wordpress.org/support/topic/1-critical-issue-autoloaded-options-could-affect-performance-performance/)
* WordPress.org support: [autoloaded `wp_installer_settings`](https://wordpress.org/support/topic/autoload-wp_installer_settings/)
* Core Trac: [#61764 Site Health: Autoloaded options could affect performance](https://core.trac.wordpress.org/ticket/61764)
* Make/Core: [Options API: Disabling autoload for large options](https://make.wordpress.org/core/2024/06/18/options-api-disabling-autoload-for-large-options/)

## Requirements

* PHP 8.2 or newer
* WP-CLI 2.5 or newer
* WordPress 6.3 or newer (tested in CI on 6.3, 6.5 and the latest release)

## Installation

As a WP-CLI package, straight from GitHub:

```sh
wp package install https://github.com/thanhan92f1/wp-autoload-audit.git
```

From a release zip (download it and check it against `SHA256SUMS` first):

```sh
sha256sum -c SHA256SUMS
wp package install wp-autoload-audit-0.1.0.zip
# or, without installing anything, load it for a single run:
unzip wp-autoload-audit-0.1.0.zip
wp --require=wp-autoload-audit/command.php autoload-audit report
```

With Composer in a project that runs WP-CLI from `vendor/bin/wp` (the package
is not on Packagist, so add the repository first):

```sh
composer config repositories.wp-autoload-audit vcs https://github.com/thanhan92f1/wp-autoload-audit
composer require --dev thanhan92f1/wp-autoload-audit:^0.1
```

## Usage

### `wp autoload-audit report`

Largest autoloaded options first, with size, the raw `autoload` value and a
guessed owner.

```sh
wp autoload-audit report                                  # top 20, table
wp autoload-audit report --limit=0 --min-size=10k         # everything >= 10 KB
wp autoload-audit report --format=json --fields=option_name,size,owner
wp autoload-audit report --format=csv > autoload.csv
wp autoload-audit report --by-owner                       # totals per plugin/theme
```

Fields: `option_name`, `size` (bytes), `size_human`, `autoload`, `owner`,
`owner_type`, `confidence`, `transient`, `percent` (share of the total). With
`--by-owner`: `owner`, `owner_type`, `options`, `size`, `size_human`, `percent`.

### `wp autoload-audit summary`

Total autoloaded size compared with the Site Health threshold. The threshold
is read from the `site_status_autoloaded_options_size_limit` filter, so a
custom limit set by code is respected.

```console
$ wp autoload-audit summary --format=json
{"options":612,"total_size":1465832,"total_size_human":"1.4 MB","threshold":800000,"threshold_human":"781.3 KB","percent_of_threshold":183.2,"status":"critical"}

$ wp autoload-audit summary --fail-on-critical   # exit code 1 when critical, for cron/CI
$ wp autoload-audit summary --threshold=500k     # use your own budget
```

### `wp autoload-audit set <option>... --autoload=<on|off>`

```sh
wp autoload-audit set some_builder_css_cache --autoload=off --dry-run
wp autoload-audit set some_builder_css_cache legacy_stats_buffer --autoload=off
```

* Uses `wp_set_option_autoload()` on WordPress 6.4+ (it writes `on`/`off` on
  6.6+ and `yes`/`no` on 6.4/6.5) and falls back to writing `yes`/`no`
  directly on older versions. Caches for the option and `alloptions` are flushed.
* Options that already behave as requested are left alone, so `auto` is never
  rewritten to `on` just because you asked for "on".
* Option values are never touched.
* Turning off a WordPress core option prints a warning: core reads most of
  them on every request, so not autoloading them adds queries instead of
  saving time.
* Exits non-zero if an option does not exist or could not be changed.

### `wp autoload-audit snapshot <file>` and `restore <file>`

Take a snapshot before changing anything, so you can always go back:

```sh
wp autoload-audit snapshot autoload-before.json
wp autoload-audit set big_option another_option --autoload=off
# something broke?
wp autoload-audit restore autoload-before.json --dry-run
wp autoload-audit restore autoload-before.json
```

* The snapshot is a small JSON file holding only option **names** and their
  `autoload` values, never option values. It is written atomically with mode
  0600. Use `-` to write to STDOUT or read from STDIN.
* Transients are skipped unless you pass `--include-transients`.
* `restore` writes back the exact values (`auto`, `auto-off`, `yes`…), skips
  options that were deleted since, and leaves options created since alone.
* `restore` refuses a snapshot taken on a different site URL or table prefix
  unless you pass `--force`.

## How the owner is guessed

WordPress does not record which plugin created an option, so the owner is a
heuristic based on the option name:

| Rule | Example | Confidence |
| --- | --- | --- |
| Known core option, `{prefix}user_roles`, core widget, core transient | `rewrite_rules`, `widget_text` | high (core transients: medium) |
| `theme_mods_{stylesheet}` | `theme_mods_twentytwentyfour` | high |
| Name starts with a plugin/theme slug, main file name or text domain followed by `_`/`-` (dashes and underscores are equivalent) | `contact_form_7_settings` for `contact-form-7` | high |
| Name starts with a long (5+ chars) slug without separator | `woocommercedata` | medium |
| Name starts with the first word of a multi-word slug (generic words such as `wp`, `easy`, `simple` are ignored) | `acme_cache` for `acme-forms` | low |
| Transients | `_transient_myplugin_x` | as above, `transient` = yes |

The longest, most confident match wins and active plugins win ties. Inactive
components are labelled `(inactive)`. Rows from plugins that are **no longer
installed** come out as `unknown`; those are frequently the best candidates for
cleanup.

## Autoload values

| Value | Loaded on every request? | Written by |
| --- | --- | --- |
| `yes` / `no` | yes / no | WordPress before 6.6 (kept on old rows) |
| `on` / `off` | yes / no | WordPress 6.6+, explicit choice |
| `auto`, `auto-on` | yes | WordPress 6.6+, decided by core |
| `auto-off` | no | WordPress 6.6+, e.g. large options added without a flag |

The package asks WordPress which values count as autoloaded
(`wp_autoload_values_to_autoload()`, which is filterable) and falls back to
`yes` on versions before 6.6.

## Limitations

* The owner is a guess from the option name. Review it before changing
  anything, and prefer fixing the plugin (or asking its author) over flipping
  flags forever.
* Turning autoload off does not delete anything and does not shrink the
  table; the option is simply loaded on demand with one extra query. Deleting
  orphaned options is deliberately out of scope.
* Only the current site's `wp_options` table is inspected. On multisite run
  the commands per site with `--url=`; network options in `wp_sitemeta` are
  not covered.
* Sizes are the byte length of the stored (serialized) value, the same
  measure Site Health uses. The option count can differ slightly from Site
  Health's, which counts the in-memory `alloptions` array.
* A plugin may set its option back to autoload on its next update. Re-run
  `report` after plugin updates.

## Development

See [CONTRIBUTING.md](CONTRIBUTING.md). Lint, static analysis, unit tests and
integration tests against real WordPress + MySQL all run in GitHub Actions.

## License

MIT, see [LICENSE](LICENSE).
