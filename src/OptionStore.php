<?php

declare(strict_types=1);

namespace AutoloadAudit;

use RuntimeException;

/**
 * Database access for the `wp_options` table of the current site.
 *
 * Reads go straight to the table (not through `get_option()`), because the
 * Options API hides the autoload flag and serves values from the object cache.
 *
 * @phpstan-import-type Row from Report
 */
final class OptionStore
{
    public function __construct(private readonly \wpdb $db)
    {
    }

    public static function fromGlobals(): self
    {
        $db = $GLOBALS['wpdb'] ?? null;
        if (!$db instanceof \wpdb) {
            throw new RuntimeException('WordPress database ($wpdb) is not available.');
        }

        return new self($db);
    }

    public function tablePrefix(): string
    {
        return $this->db->prefix;
    }

    /**
     * Values the running WordPress treats as autoloaded. Uses
     * `wp_autoload_values_to_autoload()` on 6.6+ (it is filterable) and `yes`
     * on older versions.
     *
     * @return list<string>
     */
    public static function autoloadedValues(): array
    {
        if (function_exists('wp_autoload_values_to_autoload')) {
            $values = [];
            foreach ((array) wp_autoload_values_to_autoload() as $value) {
                $value = is_scalar($value) ? AutoloadValue::normalize((string) $value) : '';
                if ($value !== '') {
                    $values[] = $value;
                }
            }
            if ($values !== []) {
                return $values;
            }
        }

        return AutoloadValue::LEGACY_AUTOLOADED;
    }

    /**
     * All autoloaded rows with the byte length of their value (what Site
     * Health sums up).
     *
     * @param list<string> $autoloadedValues
     * @return list<Row>
     */
    public function autoloadedRows(array $autoloadedValues): array
    {
        if ($autoloadedValues === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($autoloadedValues), '%s'));
        $query = "SELECT option_name, LENGTH(option_value) AS size, autoload FROM {$this->db->options}"
            . " WHERE autoload IN ({$placeholders})";
        // The table name comes from $wpdb and every value goes through a placeholder.
        $sql = $this->db->prepare($query, ...$autoloadedValues); // @phpstan-ignore argument.type

        return $this->rows((string) $sql);
    }

    /**
     * Autoload value of every option (name => raw value), optionally without
     * transients.
     *
     * @return array<array-key, string>
     */
    public function allFlags(bool $includeTransients): array
    {
        $query = "SELECT option_name, 0 AS size, autoload FROM {$this->db->options}";
        if ($includeTransients) {
            $sql = $query;
        } else {
            $query .= ' WHERE option_name NOT LIKE %s AND option_name NOT LIKE %s';
            $transient = $this->db->esc_like('_transient_') . '%';
            $siteTransient = $this->db->esc_like('_site_transient_') . '%';
            $sql = (string) $this->db->prepare($query, $transient, $siteTransient); // @phpstan-ignore argument.type
        }

        $flags = [];
        foreach ($this->rows($sql) as $row) {
            $flags[$row['option_name']] = $row['autoload'];
        }

        return $flags;
    }

    /**
     * Current autoload value of one option, or null if the option does not exist.
     */
    public function autoloadOf(string $option): ?string
    {
        $query = "SELECT autoload FROM {$this->db->options} WHERE option_name = %s LIMIT 1";
        $sql = $this->db->prepare($query, $option); // @phpstan-ignore argument.type
        $value = $this->db->get_var((string) $sql);

        return is_string($value) ? $value : null;
    }

    /**
     * Writes a raw autoload value. Used for restoring snapshots exactly and as
     * a fallback when `wp_set_option_autoload()` does not exist (< 6.4).
     */
    public function writeAutoload(string $option, string $value): bool
    {
        $updated = $this->db->update(
            $this->db->options,
            ['autoload' => $value],
            ['option_name' => $option],
            ['%s'],
            ['%s']
        );
        $this->flushCaches($option);

        return $updated !== false;
    }

    /**
     * Drops the cached copies that would otherwise keep serving the old flag.
     */
    public function flushCaches(string $option): void
    {
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
        wp_cache_delete($option, 'options');
    }

    /**
     * @return list<Row>
     */
    private function rows(string $sql): array
    {
        $results = $this->db->get_results($sql, 'ARRAY_A');
        if (!is_array($results)) {
            throw new RuntimeException('Could not read the options table: ' . $this->db->last_error);
        }

        $rows = [];
        foreach ($results as $result) {
            if (!is_array($result)) {
                continue;
            }
            $rows[] = [
                'option_name' => (string) ($result['option_name'] ?? ''),
                'size' => (int) ($result['size'] ?? 0),
                'autoload' => (string) ($result['autoload'] ?? ''),
            ];
        }

        return $rows;
    }
}
