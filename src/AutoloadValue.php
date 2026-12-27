<?php

declare(strict_types=1);

namespace AutoloadAudit;

use InvalidArgumentException;

/**
 * Knowledge about the values stored in the `wp_options.autoload` column.
 *
 * Before WordPress 6.6 the column held `yes` or `no`. WordPress 6.6 introduced
 * `on`/`off` for explicit choices and `auto`, `auto-on`, `auto-off` for values
 * where WordPress decides (for example, large options added without an explicit
 * flag become `auto-off`). Older rows keep their `yes`/`no` values, so a real
 * database usually contains a mix of both generations.
 */
final class AutoloadValue
{
    /**
     * Values that WordPress 6.6+ loads on every request, as returned by
     * `wp_autoload_values_to_autoload()` without filters.
     */
    public const AUTOLOADED = ['yes', 'on', 'auto-on', 'auto'];

    /** Values that are explicitly or implicitly not autoloaded. */
    public const NOT_AUTOLOADED = ['no', 'off', 'auto-off'];

    /** Values written by WordPress before 6.6 (only `yes` was loaded). */
    public const LEGACY_AUTOLOADED = ['yes'];

    private const TRUTHY = ['1', 'on', 'yes', 'true', 'y'];
    private const FALSY = ['0', 'off', 'no', 'false', 'n'];

    private function __construct()
    {
    }

    /**
     * Lower-cases and trims a raw column value. Unknown values are returned
     * normalised but otherwise unchanged so they can be reported as-is.
     */
    public static function normalize(?string $raw): string
    {
        return strtolower(trim((string) $raw));
    }

    public static function isKnown(?string $raw): bool
    {
        $value = self::normalize($raw);

        return in_array($value, self::AUTOLOADED, true) || in_array($value, self::NOT_AUTOLOADED, true);
    }

    /**
     * Whether a row with this value is loaded by `wp_load_alloptions()`.
     *
     * @param list<string> $autoloadedValues The values the running WordPress
     *                                       treats as autoloaded.
     */
    public static function isAutoloaded(?string $raw, array $autoloadedValues = self::AUTOLOADED): bool
    {
        return in_array(self::normalize($raw), $autoloadedValues, true);
    }

    /**
     * Whether WordPress picked the value itself (`auto*`) rather than the code
     * that added the option.
     */
    public static function isAutomatic(?string $raw): bool
    {
        return str_starts_with(self::normalize($raw), 'auto');
    }

    /**
     * Parses a user supplied on/off intent (`on`, `off`, `yes`, `no`, `true`,
     * `false`, `1`, `0`).
     *
     * @throws InvalidArgumentException When the input is not recognised.
     */
    public static function parseIntent(string $input): bool
    {
        $value = self::normalize($input);
        if (in_array($value, self::TRUTHY, true)) {
            return true;
        }
        if (in_array($value, self::FALSY, true)) {
            return false;
        }

        throw new InvalidArgumentException(
            sprintf('Invalid autoload value "%s". Use one of: on, off, yes, no.', $input)
        );
    }

    /**
     * Column value to write when changing a flag without
     * `wp_set_option_autoload()` (WordPress < 6.4). Those versions only
     * understand `yes`/`no`.
     */
    public static function legacyFlag(bool $autoload): string
    {
        return $autoload ? 'yes' : 'no';
    }

    /**
     * Whether a row already has the requested autoload behaviour, so a change
     * would be a no-op.
     *
     * @param list<string> $autoloadedValues
     */
    public static function matchesIntent(?string $raw, bool $autoload, array $autoloadedValues = self::AUTOLOADED): bool
    {
        return self::isAutoloaded($raw, $autoloadedValues) === $autoload;
    }
}
