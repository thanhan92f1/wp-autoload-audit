<?php

declare(strict_types=1);

namespace AutoloadAudit;

use InvalidArgumentException;

/**
 * Converts between byte counts and short human readable strings.
 *
 * Uses binary multiples (1 KB = 1024 bytes) like WordPress' `size_format()`,
 * so numbers line up with what Site Health displays.
 */
final class SizeFormatter
{
    private const UNITS = ['B', 'KB', 'MB', 'GB', 'TB'];

    private function __construct()
    {
    }

    /**
     * @throws InvalidArgumentException For negative sizes or decimals.
     */
    public static function format(int $bytes, int $decimals = 1): string
    {
        if ($bytes < 0) {
            throw new InvalidArgumentException('Size cannot be negative.');
        }
        if ($decimals < 0) {
            throw new InvalidArgumentException('Decimals cannot be negative.');
        }

        $unit = 0;
        $value = (float) $bytes;
        $last = count(self::UNITS) - 1;
        while ($value >= 1024 && $unit < $last) {
            $value /= 1024;
            $unit++;
        }

        // Rounding can push e.g. 1023.96 KB to "1024.0 KB"; promote it instead.
        if ($unit < $last && round($value, $decimals) >= 1024) {
            $value /= 1024;
            $unit++;
        }

        if ($unit === 0) {
            return sprintf('%d B', $bytes);
        }

        return sprintf('%s %s', number_format($value, $decimals, '.', ''), self::UNITS[$unit]);
    }

    /**
     * Parses sizes such as `2048`, `10k`, `10 KB`, `1.5M`, `1mb` into bytes.
     *
     * @throws InvalidArgumentException When the string is not a size.
     */
    public static function parse(string $input): int
    {
        $value = strtolower(trim($input));
        if (preg_match('/^(\d+(?:\.\d+)?)\s*(?:([kmgt])(?:i?b)?|b)?$/', $value, $matches) !== 1) {
            throw new InvalidArgumentException(
                sprintf('Invalid size "%s". Examples: 2048, 10k, 1.5MB.', $input)
            );
        }

        $unit = $matches[2] ?? '';
        $exponent = $unit === '' ? 0 : (int) strpos('kmgt', $unit) + 1;
        $bytes = (float) $matches[1] * (1024 ** $exponent);
        if ($bytes > PHP_INT_MAX) {
            throw new InvalidArgumentException(sprintf('Size "%s" is too large.', $input));
        }

        return (int) round($bytes);
    }
}
