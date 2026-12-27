<?php

declare(strict_types=1);

namespace AutoloadAudit;

use InvalidArgumentException;
use WP_CLI;
use WP_CLI\Utils;

/**
 * Audits autoloaded options and changes their autoload flag safely.
 *
 * Autoloaded options are loaded on every request. Since WordPress 6.6 Site
 * Health reports a critical issue when they add up to more than 800 KB.
 *
 * ## EXAMPLES
 *
 *     # Show the 20 largest autoloaded options and who probably owns them
 *     $ wp autoload-audit report
 *
 *     # Total size compared with the Site Health threshold
 *     $ wp autoload-audit summary
 *
 *     # Which plugins use the most autoloaded space
 *     $ wp autoload-audit report --by-owner
 *
 *     # Stop autoloading a large option (preview first)
 *     $ wp autoload-audit set my_big_option --autoload=off --dry-run
 *     $ wp autoload-audit set my_big_option --autoload=off
 *
 * @phpstan-import-type Summary from Report
 */
final class Command
{
    /**
     * Lists the largest autoloaded options with a guess of which plugin or theme owns them.
     *
     * The owner is guessed from the option name (WordPress does not record who
     * created an option), with a confidence of high, medium or low. Options
     * from plugins that are no longer installed show up as "unknown".
     *
     * ## OPTIONS
     *
     * [--limit=<number>]
     * : Show at most this many rows. Use 0 for all.
     * ---
     * default: 20
     * ---
     *
     * [--min-size=<size>]
     * : Skip options smaller than this, e.g. 2048, 10k or 1MB.
     * ---
     * default: 0
     * ---
     *
     * [--by-owner]
     * : Sum sizes per guessed owner instead of listing options.
     *
     * [--fields=<fields>]
     * : Comma separated list of fields to show. Options: option_name, size,
     * size_human, autoload, owner, owner_type, confidence, transient, percent.
     * With --by-owner: owner, owner_type, options, size, size_human, percent.
     *
     * [--format=<format>]
     * : Output format. In table format a summary line is printed first.
     * ---
     * default: table
     * options:
     *   - table
     *   - json
     *   - csv
     *   - yaml
     *   - count
     * ---
     *
     * ## EXAMPLES
     *
     *     # Top 20 autoloaded options
     *     $ wp autoload-audit report
     *
     *     # Everything above 10 KB as JSON, with raw byte sizes
     *     $ wp autoload-audit report --limit=0 --min-size=10k --format=json
     *
     *     # Space used per plugin/theme
     *     $ wp autoload-audit report --by-owner
     *
     * @param list<string>               $args
     * @param array<string, string|bool> $assocArgs
     */
    public function report(array $args, array $assocArgs): void
    {
        $this->guard(fn () => $this->runReport($args, $assocArgs));
    }

    /**
     * @param list<string>               $args
     * @param array<string, string|bool> $assocArgs
     */
    private function runReport(array $args, array $assocArgs): void
    {
        $format = (string) Utils\get_flag_value($assocArgs, 'format', 'table');
        $byOwner = (bool) Utils\get_flag_value($assocArgs, 'by-owner', false);

        $limit = $this->nonNegativeInt((string) Utils\get_flag_value($assocArgs, 'limit', '20'), 'limit');
        $minSize = SizeFormatter::parse((string) Utils\get_flag_value($assocArgs, 'min-size', '0'));
        $allowed = $byOwner ? Report::OWNER_FIELDS : Report::ALL_FIELDS;
        $defaults = $byOwner ? ['owner', 'options', 'size_human', 'percent'] : Report::DEFAULT_FIELDS;
        $fieldsArg = Utils\get_flag_value($assocArgs, 'fields');
        $fields = is_string($fieldsArg) ? Report::parseFields($fieldsArg, $allowed) : $defaults;

        $store = OptionStore::fromGlobals();
        $rows = $store->autoloadedRows(OptionStore::autoloadedValues());
        $guesser = new OwnerGuesser($this->components(), $store->tablePrefix());

        if ($format === 'table') {
            WP_CLI::log($this->summaryLine(Report::summary($rows, $this->threshold($assocArgs))));
        }

        $items = $byOwner
            ? Report::byOwner($rows, $guesser, $limit)
            : Report::items($rows, $guesser, $limit, $minSize);

        if ($items === [] && $format === 'table') {
            WP_CLI::log('No autoloaded options match.');

            return;
        }

        Utils\format_items($format, $items, $fields);
    }

    /**
     * Shows the total size of autoloaded options compared with the Site Health threshold.
     *
     * The threshold is the value of the `site_status_autoloaded_options_size_limit`
     * filter (800 KB by default), unless --threshold is given.
     *
     * ## OPTIONS
     *
     * [--threshold=<size>]
     * : Compare against this size instead, e.g. 500k.
     *
     * [--fail-on-critical]
     * : Exit with status 1 when the total is at or above the threshold. Handy in
     * monitoring and CI.
     *
     * [--format=<format>]
     * : Output format.
     * ---
     * default: table
     * options:
     *   - table
     *   - json
     *   - yaml
     * ---
     *
     * ## EXAMPLES
     *
     *     $ wp autoload-audit summary
     *     $ wp autoload-audit summary --format=json --fail-on-critical
     *
     * @param list<string>               $args
     * @param array<string, string|bool> $assocArgs
     */
    public function summary(array $args, array $assocArgs): void
    {
        $this->guard(fn () => $this->runSummary($args, $assocArgs));
    }

    /**
     * @param list<string>               $args
     * @param array<string, string|bool> $assocArgs
     */
    private function runSummary(array $args, array $assocArgs): void
    {
        $format = (string) Utils\get_flag_value($assocArgs, 'format', 'table');
        $store = OptionStore::fromGlobals();
        $rows = $store->autoloadedRows(OptionStore::autoloadedValues());
        $summary = Report::summary($rows, $this->threshold($assocArgs));

        if ($format === 'table') {
            $pairs = [];
            foreach ($summary as $field => $value) {
                $pairs[] = ['field' => $field, 'value' => (string) $value];
            }
            Utils\format_items('table', $pairs, ['field', 'value']);
        } else {
            WP_CLI::print_value($summary, ['format' => $format]);
        }

        $failOnCritical = (bool) Utils\get_flag_value($assocArgs, 'fail-on-critical', false);
        if ($failOnCritical && $summary['status'] === Report::STATUS_CRITICAL) {
            WP_CLI::halt(1);
        }
    }

    /**
     * Turns autoload on or off for one or more options.
     *
     * Uses wp_set_option_autoload() on WordPress 6.4+ (which writes `on`/`off`
     * on 6.6+) and falls back to writing `yes`/`no` directly on older versions.
     * Options that already behave as requested are left untouched, so an
     * `auto` value is not rewritten as `on`.
     *
     * Tip: take a snapshot first with `wp autoload-audit snapshot` so you can roll back.
     *
     * ## OPTIONS
     *
     * <option>...
     * : One or more option names.
     *
     * --autoload=<value>
     * : Whether the options should be autoloaded.
     * ---
     * options:
     *   - on
     *   - off
     *   - yes
     *   - no
     * ---
     *
     * [--dry-run]
     * : Show what would change without writing anything.
     *
     * ## EXAMPLES
     *
     *     $ wp autoload-audit set my_plugin_cache --autoload=off --dry-run
     *     $ wp autoload-audit set my_plugin_cache another_option --autoload=off
     *     $ wp autoload-audit set my_plugin_settings --autoload=on
     *
     * @param list<string>               $args
     * @param array<string, string|bool> $assocArgs
     */
    public function set(array $args, array $assocArgs): void
    {
        $this->guard(fn () => $this->runSet($args, $assocArgs));
    }

    /**
     * @param list<string>               $args
     * @param array<string, string|bool> $assocArgs
     */
    private function runSet(array $args, array $assocArgs): void
    {
        $autoload = AutoloadValue::parseIntent((string) Utils\get_flag_value($assocArgs, 'autoload', ''));
        $dryRun = (bool) Utils\get_flag_value($assocArgs, 'dry-run', false);

        $store = OptionStore::fromGlobals();
        $autoloadedValues = OptionStore::autoloadedValues();
        $coreGuesser = new OwnerGuesser([], $store->tablePrefix());
        $wanted = $autoload ? 'on' : 'off';
        $counts = ['changed' => 0, 'unchanged' => 0, 'missing' => 0, 'failed' => 0];

        foreach (array_values(array_unique($args)) as $option) {
            $current = $store->autoloadOf($option);
            if ($current === null) {
                WP_CLI::warning(sprintf("Option '%s' does not exist.", $option));
                $counts['missing']++;
                continue;
            }

            if (AutoloadValue::matchesIntent($current, $autoload, $autoloadedValues)) {
                WP_CLI::log(sprintf("'%s' is already %s (autoload = '%s').", $option, $wanted, $current));
                $counts['unchanged']++;
                continue;
            }

            if (!$autoload && $coreGuesser->guess($option)->type === OwnerGuess::TYPE_CORE) {
                $warning = sprintf(
                    "'%s' is a WordPress core option that is read on most requests; "
                    . 'not autoloading it usually adds a query instead of saving time.',
                    $option
                );
                WP_CLI::warning($warning);
            }

            if ($dryRun) {
                WP_CLI::log(sprintf("Would turn autoload %s for '%s' (currently '%s').", $wanted, $option, $current));
                $counts['changed']++;
                continue;
            }

            if ($this->applyAutoload($store, $option, $autoload, $autoloadedValues)) {
                $done = sprintf(
                    "Turned autoload %s for '%s' ('%s' -> '%s').",
                    $wanted,
                    $option,
                    $current,
                    $store->autoloadOf($option) ?? '?'
                );
                WP_CLI::log($done);
                $counts['changed']++;
            } else {
                WP_CLI::warning(sprintf("Could not change autoload for '%s'.", $option));
                $counts['failed']++;
            }
        }

        $message = sprintf(
            '%s %d, unchanged %d, missing %d, failed %d.',
            $dryRun ? 'Dry run: would change' : 'Changed',
            $counts['changed'],
            $counts['unchanged'],
            $counts['missing'],
            $counts['failed']
        );
        if ($counts['missing'] > 0 || $counts['failed'] > 0) {
            WP_CLI::error($message);
        }
        WP_CLI::success($message);
    }

    /**
     * Runs a command body and reports invalid input as a WP-CLI error.
     *
     * @param callable(): void $body
     */
    private function guard(callable $body): void
    {
        try {
            $body();
        } catch (InvalidArgumentException $e) {
            WP_CLI::error($e->getMessage());
        }
    }

    /**
     * @param list<string> $autoloadedValues
     */
    private function applyAutoload(OptionStore $store, string $option, bool $autoload, array $autoloadedValues): bool
    {
        if (function_exists('wp_set_option_autoload')) {
            wp_set_option_autoload($option, $autoload);
        } else {
            $store->writeAutoload($option, AutoloadValue::legacyFlag($autoload));
        }

        // Trust the database, not the return value: core returns false for no-ops too.
        return AutoloadValue::matchesIntent($store->autoloadOf($option), $autoload, $autoloadedValues);
    }

    /**
     * Installed plugins (including must-use) and themes, for owner guessing.
     *
     * @return list<Component>
     */
    private function components(): array
    {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $components = [];
        foreach (get_plugins() as $file => $headers) {
            $components[] = Component::fromPluginFile((string) $file, $headers, is_plugin_active((string) $file));
        }
        foreach (get_mu_plugins() as $file => $headers) {
            $components[] = Component::fromPluginFile((string) $file, $headers, true);
        }

        $activeThemes = array_unique([get_stylesheet(), get_template()]);
        foreach (wp_get_themes() as $slug => $theme) {
            $textDomain = $theme->get('TextDomain');
            $components[] = new Component(
                Component::THEME,
                (string) $slug,
                in_array((string) $slug, $activeThemes, true),
                is_string($textDomain) && $textDomain !== '' ? [$textDomain] : []
            );
        }

        return $components;
    }

    /**
     * @param array<string, string|bool> $assocArgs
     */
    private function threshold(array $assocArgs): int
    {
        $override = Utils\get_flag_value($assocArgs, 'threshold');
        if (is_string($override) && $override !== '') {
            return SizeFormatter::parse($override);
        }

        $filtered = apply_filters('site_status_autoloaded_options_size_limit', Report::DEFAULT_THRESHOLD);

        return is_numeric($filtered) ? (int) $filtered : Report::DEFAULT_THRESHOLD;
    }

    /**
     * @param Summary $summary
     */
    private function summaryLine(array $summary): string
    {
        return sprintf(
            'Autoloaded options: %d, total %s = %s%% of the %s Site Health threshold (%s).',
            $summary['options'],
            $summary['total_size_human'],
            $summary['percent_of_threshold'],
            $summary['threshold_human'],
            $summary['status']
        );
    }

    private function nonNegativeInt(string $value, string $name): int
    {
        if (preg_match('/^\d+$/', trim($value)) !== 1) {
            throw new InvalidArgumentException(sprintf('--%s must be a non-negative integer.', $name));
        }

        return (int) trim($value);
    }
}
