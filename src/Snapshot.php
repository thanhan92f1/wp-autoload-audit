<?php

declare(strict_types=1);

namespace AutoloadAudit;

use InvalidArgumentException;
use JsonException;

/**
 * A JSON snapshot of the autoload flag of every option, used to roll back
 * changes made with `set` (or by anything else).
 *
 * Only option names and autoload values are stored, never option values, so
 * the file is small and contains no secrets.
 *
 * @phpstan-type Change array{option: string, from: string, to: string}
 * @phpstan-type Plan array{changes: list<Change>, missing: list<string>, unchanged: int}
 * @phpstan-type Data array{
 *     format: string,
 *     created_at: string,
 *     site_url: string,
 *     wp_version: string,
 *     table_prefix: string,
 *     options: array<array-key, string>
 * }
 */
final class Snapshot
{
    public const FORMAT = 'wp-autoload-audit/1';

    private const META_KEYS = ['created_at', 'site_url', 'wp_version', 'table_prefix'];

    private function __construct()
    {
    }

    /**
     * @param array<array-key, string> $flags Option name => raw autoload value.
     * @param array<string, string>    $meta  created_at, site_url, wp_version, table_prefix.
     * @return Data
     */
    public static function create(array $flags, array $meta): array
    {
        $options = [];
        foreach ($flags as $name => $value) {
            // PHP turns numeric names such as "123" into integer keys; readers cast them back.
            $options[(string) $name] = $value;
        }
        ksort($options, SORT_STRING);

        return [
            'format' => self::FORMAT,
            'created_at' => $meta['created_at'] ?? '',
            'site_url' => $meta['site_url'] ?? '',
            'wp_version' => $meta['wp_version'] ?? '',
            'table_prefix' => $meta['table_prefix'] ?? '',
            'options' => $options,
        ];
    }

    /**
     * @param Data $data
     * @throws InvalidArgumentException When the data cannot be encoded (e.g. invalid UTF-8).
     */
    public static function encode(array $data): string
    {
        try {
            $json = json_encode(
                $data,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                | JSON_FORCE_OBJECT | JSON_THROW_ON_ERROR
            );
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Could not encode snapshot: ' . $e->getMessage(), 0, $e);
        }

        return $json . "\n";
    }

    /**
     * Parses and validates a snapshot file.
     *
     * @return Data
     * @throws InvalidArgumentException When the JSON is not a valid snapshot.
     */
    public static function decode(string $json): array
    {
        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Snapshot is not valid JSON: ' . $e->getMessage(), 0, $e);
        }

        if (!is_array($data) || ($data['format'] ?? null) !== self::FORMAT) {
            throw new InvalidArgumentException(
                sprintf('Not a wp-autoload-audit snapshot (expected format "%s").', self::FORMAT)
            );
        }

        $rawOptions = $data['options'] ?? null;
        if (!is_array($rawOptions)) {
            throw new InvalidArgumentException('Snapshot has no "options" object.');
        }

        $options = [];
        foreach ($rawOptions as $name => $value) {
            // json_decode() turns numeric keys such as "123" into integers.
            $name = (string) $name;
            if ($name === '' || !is_string($value) || !AutoloadValue::isKnown($value)) {
                $message = sprintf(
                    'Invalid entry for option "%s" in snapshot: autoload must be one of %s.',
                    $name,
                    implode(', ', [...AutoloadValue::AUTOLOADED, ...AutoloadValue::NOT_AUTOLOADED])
                );
                throw new InvalidArgumentException($message);
            }
            $options[$name] = $value;
        }

        $meta = [];
        foreach (self::META_KEYS as $key) {
            $meta[$key] = isset($data[$key]) && is_string($data[$key]) ? $data[$key] : '';
        }

        return self::create($options, $meta);
    }

    /**
     * Works out what restoring a snapshot would change.
     *
     * Options that no longer exist are reported as missing; options created
     * after the snapshot are left alone.
     *
     * @param array<array-key, string> $snapshot Option name => autoload value from the snapshot.
     * @param array<array-key, string> $current  Option name => autoload value now.
     * @return Plan
     */
    public static function plan(array $snapshot, array $current): array
    {
        $currentByName = [];
        foreach ($current as $name => $value) {
            $currentByName[(string) $name] = $value;
        }

        $changes = [];
        $missing = [];
        $unchanged = 0;
        foreach ($snapshot as $name => $wanted) {
            $name = (string) $name;
            if (!array_key_exists($name, $currentByName)) {
                $missing[] = $name;
                continue;
            }
            $now = $currentByName[$name];
            if (AutoloadValue::normalize($now) === AutoloadValue::normalize($wanted)) {
                $unchanged++;
                continue;
            }
            $changes[] = ['option' => $name, 'from' => $now, 'to' => $wanted];
        }

        return ['changes' => $changes, 'missing' => $missing, 'unchanged' => $unchanged];
    }
}
