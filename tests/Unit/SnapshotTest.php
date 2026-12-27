<?php

declare(strict_types=1);

namespace AutoloadAudit\Tests\Unit;

use AutoloadAudit\Snapshot;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SnapshotTest extends TestCase
{
    private const META = [
        'created_at' => '2026-01-02T03:04:05Z',
        'site_url' => 'https://example.com',
        'wp_version' => '6.7.1',
        'table_prefix' => 'wp_',
    ];

    public function testCreateSortsOptionsAndFillsMeta(): void
    {
        $flags = ['zeta' => 'off', 'alpha' => 'auto', 'mid' => 'yes'];
        $data = Snapshot::create($flags, ['site_url' => 'https://example.com']);

        self::assertSame(Snapshot::FORMAT, $data['format']);
        self::assertSame('https://example.com', $data['site_url']);
        self::assertSame('', $data['wp_version']);
        self::assertSame(['alpha', 'mid', 'zeta'], array_keys($data['options']));
    }

    public function testRoundTrip(): void
    {
        $flags = ['blogname' => 'yes', 'big_cache' => 'auto-off', 'plugin_settings' => 'on'];
        $json = Snapshot::encode(Snapshot::create($flags, self::META));

        self::assertStringEndsWith("\n", $json);
        self::assertStringContainsString('"site_url": "https://example.com"', $json);

        $decoded = Snapshot::decode($json);
        self::assertSame(self::META['created_at'], $decoded['created_at']);
        self::assertSame(self::META['table_prefix'], $decoded['table_prefix']);
        self::assertSame(
            ['big_cache' => 'auto-off', 'blogname' => 'yes', 'plugin_settings' => 'on'],
            $decoded['options']
        );
    }

    public function testNumericOptionNamesSurviveRoundTrip(): void
    {
        $json = Snapshot::encode(Snapshot::create(['0' => 'yes', '1' => 'no'], self::META));

        // Must stay a JSON object, not become a list.
        self::assertStringContainsString('"0": "yes"', $json);

        $decoded = Snapshot::decode($json);
        self::assertSame(['yes', 'no'], array_values($decoded['options']));
        self::assertSame(['0', '1'], array_map('strval', array_keys($decoded['options'])));
    }

    public function testEmptySnapshotRoundTrip(): void
    {
        $decoded = Snapshot::decode(Snapshot::encode(Snapshot::create([], self::META)));

        self::assertSame([], $decoded['options']);
    }

    public function testEncodeRejectsInvalidUtf8(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Snapshot::encode(Snapshot::create(["bad\xB1name" => 'yes'], self::META));
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function invalidProvider(): iterable
    {
        yield 'not json' => ['{nope', 'not valid JSON'];
        yield 'scalar' => ['"hello"', 'Not a wp-autoload-audit snapshot'];
        yield 'wrong format' => ['{"format":"other/1","options":{}}', 'Not a wp-autoload-audit snapshot'];
        yield 'no options' => ['{"format":"wp-autoload-audit/1"}', 'no "options" object'];
        yield 'options not object' => ['{"format":"wp-autoload-audit/1","options":"x"}', 'no "options" object'];
        yield 'bad value' => [
            '{"format":"wp-autoload-audit/1","options":{"a":"maybe"}}',
            'Invalid entry for option "a"',
        ];
        yield 'non string value' => [
            '{"format":"wp-autoload-audit/1","options":{"a":true}}',
            'Invalid entry for option "a"',
        ];
        yield 'empty name' => ['{"format":"wp-autoload-audit/1","options":{"":"yes"}}', 'Invalid entry for option ""'];
    }

    #[DataProvider('invalidProvider')]
    public function testDecodeRejectsInvalidSnapshots(string $json, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        Snapshot::decode($json);
    }

    public function testDecodeIgnoresNonStringMeta(): void
    {
        $decoded = Snapshot::decode('{"format":"wp-autoload-audit/1","site_url":42,"options":{"a":"on"}}');

        self::assertSame('', $decoded['site_url']);
        self::assertSame(['a' => 'on'], $decoded['options']);
    }

    public function testPlan(): void
    {
        $snapshot = [
            'same' => 'yes',
            'same_case' => 'ON',
            'changed' => 'auto',
            'turned_off' => 'yes',
            'deleted' => 'no',
        ];
        $current = [
            'same' => 'yes',
            'same_case' => 'on',
            'changed' => 'off',
            'turned_off' => 'no',
            'new_option' => 'on',
        ];

        $plan = Snapshot::plan($snapshot, $current);

        self::assertSame([
            ['option' => 'changed', 'from' => 'off', 'to' => 'auto'],
            ['option' => 'turned_off', 'from' => 'no', 'to' => 'yes'],
        ], $plan['changes']);
        self::assertSame(['deleted'], $plan['missing']);
        self::assertSame(2, $plan['unchanged']);
    }

    public function testPlanRestoresExactRawValueEvenIfBehaviourMatches(): void
    {
        // 'yes' and 'on' are both autoloaded, but restore puts back the exact value.
        $plan = Snapshot::plan(['opt' => 'yes'], ['opt' => 'on']);

        self::assertSame([['option' => 'opt', 'from' => 'on', 'to' => 'yes']], $plan['changes']);
    }

    public function testPlanWithIntegerKeys(): void
    {
        $plan = Snapshot::plan([123 => 'no'], [123 => 'yes']);

        self::assertSame([['option' => '123', 'from' => 'yes', 'to' => 'no']], $plan['changes']);
    }
}
