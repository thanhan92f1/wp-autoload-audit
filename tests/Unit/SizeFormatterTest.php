<?php

declare(strict_types=1);

namespace AutoloadAudit\Tests\Unit;

use AutoloadAudit\SizeFormatter;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SizeFormatterTest extends TestCase
{
    /**
     * @return iterable<string, array{0: int, 1: string}>
     */
    public static function formatProvider(): iterable
    {
        yield 'zero' => [0, '0 B'];
        yield 'bytes' => [1023, '1023 B'];
        yield 'one KB' => [1024, '1.0 KB'];
        yield 'fraction KB' => [1536, '1.5 KB'];
        yield 'site health threshold' => [800000, '781.3 KB'];
        yield 'rounding promotes unit' => [1048575, '1.0 MB'];
        yield 'MB' => [6 * 1024 * 1024, '6.0 MB'];
        yield 'GB' => [3 * 1024 ** 3, '3.0 GB'];
        yield 'TB caps' => [2048 * 1024 ** 4, '2048.0 TB'];
    }

    #[DataProvider('formatProvider')]
    public function testFormat(int $bytes, string $expected): void
    {
        self::assertSame($expected, SizeFormatter::format($bytes));
    }

    public function testFormatDecimals(): void
    {
        self::assertSame('1.50 KB', SizeFormatter::format(1536, 2));
        self::assertSame('2 KB', SizeFormatter::format(1536, 0));
    }

    public function testFormatRejectsNegativeSize(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SizeFormatter::format(-1);
    }

    public function testFormatRejectsNegativeDecimals(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SizeFormatter::format(1, -1);
    }

    /**
     * @return iterable<string, array{0: string, 1: int}>
     */
    public static function parseProvider(): iterable
    {
        yield 'plain' => ['2048', 2048];
        yield 'bytes suffix' => ['100b', 100];
        yield 'k' => ['10k', 10240];
        yield 'KB with space' => ['10 KB', 10240];
        yield 'KiB' => ['10KiB', 10240];
        yield 'decimal M' => ['1.5M', 1572864];
        yield 'mb' => ['1mb', 1048576];
        yield 'g' => ['1G', 1073741824];
        yield 'padded' => [' 800k ', 819200];
        yield 'zero' => ['0', 0];
    }

    #[DataProvider('parseProvider')]
    public function testParse(string $input, int $expected): void
    {
        self::assertSame($expected, SizeFormatter::parse($input));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function invalidParseProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'negative' => ['-1'];
        yield 'unit only' => ['kb'];
        yield 'unknown unit' => ['10x'];
        yield 'dangling i' => ['10ib'];
        yield 'words' => ['ten k'];
    }

    #[DataProvider('invalidParseProvider')]
    public function testParseRejectsInvalidInput(string $input): void
    {
        $this->expectException(InvalidArgumentException::class);
        SizeFormatter::parse($input);
    }

    public function testParseRejectsOverflow(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SizeFormatter::parse('99999999999T');
    }
}
