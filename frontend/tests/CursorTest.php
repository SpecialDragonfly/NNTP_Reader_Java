<?php

declare(strict_types=1);

namespace Reader\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Reader\Cursor;

final class CursorTest extends TestCase
{
    public function testRoundTrip(): void
    {
        $c = Cursor::parse('2026-01-02T10:00:00,7');
        self::assertNotNull($c);
        self::assertSame('2026-01-02 10:00:00', $c->ts);
        self::assertSame(7, $c->root);
        self::assertSame('2026-01-02T10:00:00,7', (string) $c);
    }

    public function testUndatedThreads(): void
    {
        $c = Cursor::parse('none,12');
        self::assertNotNull($c);
        self::assertNull($c->ts);
        self::assertSame('none,12', (string) $c);
        self::assertSame('none,3', (string) Cursor::after(null, 3));
    }

    public function testAfterDropsFractionalSeconds(): void
    {
        self::assertSame('2026-01-02T10:00:00,7', (string) Cursor::after('2026-01-02 10:00:00.123', 7));
    }

    /** @return iterable<array{string}> */
    public static function bad(): iterable
    {
        yield [''];
        yield ['2026-01-02T10:00:00'];
        yield ['2026-01-02T10:00:00,0'];
        yield ['2026-02-30T10:00:00,7'];
        yield ['2026-01-02T25:00:00,7'];
        yield ['2026-01-02 10:00:00,7'];
        yield ['2026-01-02T10:00:00,-7'];
        yield ['2026-01-02T10:00:00,99999999999999999999'];
        yield ["none,1\n"];
    }

    #[DataProvider('bad')]
    public function testRejects(string $s): void
    {
        self::assertNull(Cursor::parse($s));
    }
}
