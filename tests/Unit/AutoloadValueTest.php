<?php

declare(strict_types=1);

namespace AutoloadAudit\Tests\Unit;

use AutoloadAudit\AutoloadValue;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AutoloadValueTest extends TestCase
{
    /**
     * @return iterable<string, array{0: ?string, 1: bool}>
     */
    public static function autoloadedProvider(): iterable
    {
        yield 'legacy yes' => ['yes', true];
        yield 'legacy no' => ['no', false];
        yield '6.6 on' => ['on', true];
        yield '6.6 off' => ['off', false];
        yield '6.6 auto' => ['auto', true];
        yield '6.6 auto-on' => ['auto-on', true];
        yield '6.6 auto-off' => ['auto-off', false];
        yield 'upper case' => ['YES', true];
        yield 'padded' => [' on ', true];
        yield 'empty' => ['', false];
        yield 'null' => [null, false];
        yield 'garbage' => ['maybe', false];
    }

    #[DataProvider('autoloadedProvider')]
    public function testIsAutoloaded(?string $raw, bool $expected): void
    {
        self::assertSame($expected, AutoloadValue::isAutoloaded($raw));
    }

    public function testIsAutoloadedHonoursCustomValueList(): void
    {
        // WordPress < 6.6 only loads 'yes'.
        self::assertTrue(AutoloadValue::isAutoloaded('yes', AutoloadValue::LEGACY_AUTOLOADED));
        self::assertFalse(AutoloadValue::isAutoloaded('on', AutoloadValue::LEGACY_AUTOLOADED));
    }

    public function testNormalize(): void
    {
        self::assertSame('auto-off', AutoloadValue::normalize("  AUTO-OFF\n"));
        self::assertSame('', AutoloadValue::normalize(null));
    }

    public function testIsKnown(): void
    {
        foreach (['yes', 'no', 'on', 'off', 'auto', 'auto-on', 'auto-off', 'On'] as $value) {
            self::assertTrue(AutoloadValue::isKnown($value), $value);
        }
        self::assertFalse(AutoloadValue::isKnown('1'));
        self::assertFalse(AutoloadValue::isKnown(''));
    }

    public function testIsAutomatic(): void
    {
        self::assertTrue(AutoloadValue::isAutomatic('auto'));
        self::assertTrue(AutoloadValue::isAutomatic('auto-off'));
        self::assertFalse(AutoloadValue::isAutomatic('on'));
        self::assertFalse(AutoloadValue::isAutomatic('no'));
    }

    /**
     * @return iterable<string, array{0: string, 1: bool}>
     */
    public static function intentProvider(): iterable
    {
        foreach (['on', 'yes', 'true', '1', 'Y', ' ON '] as $value) {
            yield "truthy {$value}" => [$value, true];
        }
        foreach (['off', 'no', 'false', '0', 'n', 'Off'] as $value) {
            yield "falsy {$value}" => [$value, false];
        }
    }

    #[DataProvider('intentProvider')]
    public function testParseIntent(string $input, bool $expected): void
    {
        self::assertSame($expected, AutoloadValue::parseIntent($input));
    }

    public function testParseIntentRejectsUnknownValues(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid autoload value "auto"');
        AutoloadValue::parseIntent('auto');
    }

    public function testLegacyFlag(): void
    {
        self::assertSame('yes', AutoloadValue::legacyFlag(true));
        self::assertSame('no', AutoloadValue::legacyFlag(false));
    }

    public function testMatchesIntent(): void
    {
        self::assertTrue(AutoloadValue::matchesIntent('auto', true));
        self::assertTrue(AutoloadValue::matchesIntent('auto-off', false));
        self::assertFalse(AutoloadValue::matchesIntent('yes', false));
        self::assertFalse(AutoloadValue::matchesIntent('off', true));
        // A missing option never matches "on".
        self::assertFalse(AutoloadValue::matchesIntent(null, true));
    }
}
