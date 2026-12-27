# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.1.0] - 2026-12-27

### Added

- `wp autoload-audit report`: largest autoloaded options with size, autoload value and a
  guessed owner (plugin, theme, core) with confidence; `--by-owner`, `--limit`, `--min-size`,
  `--fields` and table/JSON/CSV/YAML/count output.
- `wp autoload-audit summary`: total autoloaded size against the Site Health threshold
  (honours the `site_status_autoloaded_options_size_limit` filter), `--fail-on-critical`.
- `wp autoload-audit set <option>... --autoload=on|off [--dry-run]` using
  `wp_set_option_autoload()` on WordPress 6.4+ with a direct-write fallback.
- Understands every autoload value used by WordPress 6.6+ (`on`, `off`, `auto`, `auto-on`,
  `auto-off`) as well as legacy `yes`/`no`.
- `wp autoload-audit snapshot <file>` saves the autoload flag of every option (names and
  flags only, file mode 0600, written atomically); `-` prints to STDOUT.
- `wp autoload-audit restore <file> [--dry-run]` writes the exact values back, refuses a
  snapshot from another site URL or table prefix unless `--force`.
- Integration tests against real WordPress (latest, 6.5, 6.3) and MySQL in CI, plus a
  `wp package install` job.
- Release workflow building a package zip (with an optimized autoloader, usable via
  `wp package install` or `wp --require`) and `SHA256SUMS`.

[Unreleased]: https://github.com/thanhan92f1/wp-autoload-audit/compare/v0.1.0...HEAD
[0.1.0]: https://github.com/thanhan92f1/wp-autoload-audit/releases/tag/v0.1.0
