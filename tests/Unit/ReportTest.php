<?php

declare(strict_types=1);

namespace AutoloadAudit\Tests\Unit;

use AutoloadAudit\Component;
use AutoloadAudit\OwnerGuesser;
use AutoloadAudit\Report;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ReportTest extends TestCase
{
    /**
     * @return list<array{option_name: string, size: int, autoload: string}>
     */
    private static function rows(): array
    {
        return [
            ['option_name' => 'siteurl', 'size' => 500, 'autoload' => 'yes'],
            ['option_name' => 'akismet_big', 'size' => 500000, 'autoload' => 'auto'],
            ['option_name' => 'akismet_small', 'size' => 1000, 'autoload' => 'on'],
            ['option_name' => 'leftover_cache', 'size' => 300000, 'autoload' => 'yes'],
            ['option_name' => 'b_tie', 'size' => 50, 'autoload' => 'on'],
            ['option_name' => 'a_tie', 'size' => 50, 'autoload' => 'on'],
        ];
    }

    private static function guesser(): OwnerGuesser
    {
        return new OwnerGuesser([new Component(Component::PLUGIN, 'akismet', true)]);
    }

    public function testItemsAreSortedBySizeThenName(): void
    {
        $items = Report::items(self::rows(), self::guesser());

        self::assertSame(
            ['akismet_big', 'leftover_cache', 'akismet_small', 'siteurl', 'a_tie', 'b_tie'],
            array_column($items, 'option_name')
        );
    }

    public function testItemFields(): void
    {
        $item = Report::items(self::rows(), self::guesser(), 1)[0];

        self::assertSame([
            'option_name' => 'akismet_big',
            'size' => 500000,
            'size_human' => '488.3 KB',
            'autoload' => 'auto',
            'owner' => 'plugin:akismet',
            'owner_type' => 'plugin',
            'confidence' => 'high',
            'transient' => 'no',
            'percent' => 62.4,
        ], $item);
        self::assertSame(Report::ALL_FIELDS, array_keys($item));
    }

    public function testLimitAndMinSize(): void
    {
        self::assertCount(2, Report::items(self::rows(), self::guesser(), 2));
        self::assertSame(
            ['akismet_big', 'leftover_cache', 'akismet_small'],
            array_column(Report::items(self::rows(), self::guesser(), 0, 1000), 'option_name')
        );
        self::assertSame([], Report::items([], self::guesser()));
    }

    public function testPercentIsRelativeToAllRowsEvenWhenFiltered(): void
    {
        $items = Report::items(self::rows(), self::guesser(), 0, 300000);

        self::assertSame(37.4, $items[1]['percent']);
    }

    public function testByOwner(): void
    {
        $groups = Report::byOwner(self::rows(), self::guesser());

        self::assertSame(['plugin:akismet', 'unknown', 'core'], array_column($groups, 'owner'));
        self::assertSame(501000, $groups[0]['size']);
        self::assertSame(2, $groups[0]['options']);
        self::assertSame(3, $groups[1]['options']);
        self::assertSame(Report::OWNER_FIELDS, array_keys($groups[0]));
        self::assertCount(1, Report::byOwner(self::rows(), self::guesser(), 1));
    }

    public function testSummaryCritical(): void
    {
        $summary = Report::summary(self::rows());

        self::assertSame(6, $summary['options']);
        self::assertSame(801600, $summary['total_size']);
        self::assertSame(800000, $summary['threshold']);
        self::assertSame('781.3 KB', $summary['threshold_human']);
        self::assertSame(100.2, $summary['percent_of_threshold']);
        self::assertSame(Report::STATUS_CRITICAL, $summary['status']);
    }

    public function testSummaryThresholdBoundary(): void
    {
        $rows = [['option_name' => 'x', 'size' => 1000, 'autoload' => 'yes']];

        // Site Health is "good" only while the total is strictly below the limit.
        self::assertSame(Report::STATUS_GOOD, Report::summary($rows, 1001)['status']);
        self::assertSame(Report::STATUS_CRITICAL, Report::summary($rows, 1000)['status']);
    }

    public function testSummaryOfEmptySite(): void
    {
        $summary = Report::summary([], 0);

        self::assertSame(0, $summary['total_size']);
        self::assertSame(0.0, $summary['percent_of_threshold']);
        self::assertSame(Report::STATUS_CRITICAL, $summary['status']);
    }

    public function testParseFields(): void
    {
        self::assertSame(['option_name', 'size'], Report::parseFields(' option_name , size,', Report::ALL_FIELDS));
    }

    public function testParseFieldsRejectsUnknown(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid field(s): nope.');
        Report::parseFields('option_name,nope', Report::ALL_FIELDS);
    }

    public function testParseFieldsRejectsEmpty(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Report::parseFields(' , ', Report::ALL_FIELDS);
    }
}
