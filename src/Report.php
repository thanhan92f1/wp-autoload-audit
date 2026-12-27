<?php

declare(strict_types=1);

namespace AutoloadAudit;

/**
 * Turns raw `wp_options` rows into report items and totals. Pure logic, no
 * WordPress calls, so it is fully unit tested.
 *
 * @phpstan-type Row array{option_name: string, size: int, autoload: string}
 * @phpstan-type Item array{
 *     option_name: string,
 *     size: int,
 *     size_human: string,
 *     autoload: string,
 *     owner: string,
 *     owner_type: string,
 *     confidence: string,
 *     transient: string,
 *     percent: float
 * }
 * @phpstan-type OwnerItem array{
 *     owner: string,
 *     owner_type: string,
 *     options: int,
 *     size: int,
 *     size_human: string,
 *     percent: float
 * }
 * @phpstan-type Summary array{
 *     options: int,
 *     total_size: int,
 *     total_size_human: string,
 *     threshold: int,
 *     threshold_human: string,
 *     percent_of_threshold: float,
 *     status: string
 * }
 */
final class Report
{
    /** Default `site_status_autoloaded_options_size_limit` (WordPress 6.6+). */
    public const DEFAULT_THRESHOLD = 800000;

    public const STATUS_GOOD = 'good';
    public const STATUS_CRITICAL = 'critical';

    public const DEFAULT_FIELDS = ['option_name', 'size_human', 'autoload', 'owner', 'confidence'];
    public const ALL_FIELDS = [
        'option_name', 'size', 'size_human', 'autoload', 'owner',
        'owner_type', 'confidence', 'transient', 'percent',
    ];
    public const OWNER_FIELDS = ['owner', 'owner_type', 'options', 'size', 'size_human', 'percent'];

    private function __construct()
    {
    }

    /**
     * Largest rows first, with owner guesses.
     *
     * @param list<Row> $rows
     * @param int       $limit   Maximum number of items, 0 for all.
     * @param int       $minSize Skip rows smaller than this many bytes.
     * @return list<Item>
     */
    public static function items(array $rows, OwnerGuesser $guesser, int $limit = 0, int $minSize = 0): array
    {
        $total = self::totalSize($rows);
        $rows = array_values(array_filter($rows, static fn (array $row): bool => $row['size'] >= $minSize));
        usort(
            $rows,
            static fn (array $a, array $b): int => [$b['size'], $a['option_name']] <=> [$a['size'], $b['option_name']]
        );
        if ($limit > 0) {
            $rows = array_slice($rows, 0, $limit);
        }

        $items = [];
        foreach ($rows as $row) {
            $guess = $guesser->guess($row['option_name']);
            $items[] = [
                'option_name' => $row['option_name'],
                'size' => $row['size'],
                'size_human' => SizeFormatter::format($row['size']),
                'autoload' => $row['autoload'],
                'owner' => $guess->label(),
                'owner_type' => $guess->type,
                'confidence' => $guess->confidence,
                'transient' => $guess->transient ? 'yes' : 'no',
                'percent' => self::percent($row['size'], $total),
            ];
        }

        return $items;
    }

    /**
     * Total size per guessed owner, largest first.
     *
     * @param list<Row> $rows
     * @return list<OwnerItem>
     */
    public static function byOwner(array $rows, OwnerGuesser $guesser, int $limit = 0): array
    {
        $total = self::totalSize($rows);
        $groups = [];
        foreach ($rows as $row) {
            $guess = $guesser->guess($row['option_name']);
            $key = $guess->label();
            $groups[$key] ??= ['owner' => $key, 'owner_type' => $guess->type, 'options' => 0, 'size' => 0];
            $groups[$key]['options']++;
            $groups[$key]['size'] += $row['size'];
        }

        $groups = array_values($groups);
        usort(
            $groups,
            static fn (array $a, array $b): int => [$b['size'], $a['owner']] <=> [$a['size'], $b['owner']]
        );
        if ($limit > 0) {
            $groups = array_slice($groups, 0, $limit);
        }

        $items = [];
        foreach ($groups as $group) {
            $items[] = [
                'owner' => $group['owner'],
                'owner_type' => $group['owner_type'],
                'options' => $group['options'],
                'size' => $group['size'],
                'size_human' => SizeFormatter::format($group['size']),
                'percent' => self::percent($group['size'], $total),
            ];
        }

        return $items;
    }

    /**
     * Totals compared with the Site Health threshold. Site Health reports a
     * critical issue when the total is *not below* the threshold.
     *
     * @param list<Row> $rows
     * @return Summary
     */
    public static function summary(array $rows, int $threshold = self::DEFAULT_THRESHOLD): array
    {
        $total = self::totalSize($rows);
        $threshold = max(0, $threshold);

        return [
            'options' => count($rows),
            'total_size' => $total,
            'total_size_human' => SizeFormatter::format($total),
            'threshold' => $threshold,
            'threshold_human' => SizeFormatter::format($threshold),
            'percent_of_threshold' => self::percent($total, $threshold),
            'status' => $total < $threshold ? self::STATUS_GOOD : self::STATUS_CRITICAL,
        ];
    }

    /**
     * @param list<Row> $rows
     */
    public static function totalSize(array $rows): int
    {
        $total = 0;
        foreach ($rows as $row) {
            $total += $row['size'];
        }

        return $total;
    }

    /**
     * Validates a `--fields` list against the allowed field names.
     *
     * @param list<string> $allowed
     * @return list<string>
     * @throws \InvalidArgumentException On unknown fields.
     */
    public static function parseFields(string $fields, array $allowed): array
    {
        $parts = array_map('trim', explode(',', $fields));
        $parsed = array_values(array_filter($parts, static fn (string $f): bool => $f !== ''));
        $unknown = array_diff($parsed, $allowed);
        if ($parsed === [] || $unknown !== []) {
            $message = sprintf(
                'Invalid field(s): %s. Allowed: %s.',
                $parsed === [] ? '(none)' : implode(', ', $unknown),
                implode(', ', $allowed)
            );
            throw new \InvalidArgumentException($message);
        }

        return $parsed;
    }

    private static function percent(int $part, int $whole): float
    {
        return $whole > 0 ? round($part / $whole * 100, 1) : 0.0;
    }
}
