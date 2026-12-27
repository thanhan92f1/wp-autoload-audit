# wp-autoload-audit

A WP-CLI package that tells you **what is bloating your autoloaded options, who
probably owns it, and lets you change autoload safely with a rollback file.**

> Status: under active development, first release coming soon.

## Why

Since WordPress 6.6, Site Health reports a critical issue,
*"Autoloaded options could affect performance"*, when the autoloaded rows of
`wp_options` add up to more than 800 KB. Every autoloaded row is read on every
request, so a few oversized rows left behind by plugins can slow down a whole site.

The warning tells you the total, but not:

* which rows are the big ones,
* which plugin or theme created them (option names are not namespaced),
* how to flip `autoload` safely without hand-written SQL, and how to undo it.

These questions come up constantly on the WordPress support forums and Trac, see
for example:

* <https://wordpress.org/support/topic/1-critical-issue-autoloaded-options-could-affect-performance-performance/>
* <https://core.trac.wordpress.org/ticket/61764>
* <https://make.wordpress.org/core/2024/06/18/options-api-disabling-autoload-for-large-options/>

## License

MIT, see [LICENSE](LICENSE).
