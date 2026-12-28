<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Admin\State;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;

final class AdminQueryFiltersTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function boundProvider(): iterable
    {
        yield 'before a day: its end' => ['before', '2026-06-30', '2026-06-30 23:59:59.000000'];
        yield 'after a day: its beginning' => ['after', '2026-06-30', '2026-06-30 00:00:00.000000'];
        yield 'before midnight' => ['before', '2026-06-30T00:00:00', '2026-06-30 00:00:00.000000'];
        yield 'before a time' => ['before', '2026-06-30 12:30', '2026-06-30 12:30:00.000000'];
    }

    /**
     * @dataProvider boundProvider
     */
    public function testDateRange(string $bound, string $value, string $expected): void
    {
        $range = AdminQueryFilters::dateRange(['createdAt' => [$bound => $value]], 'createdAt');

        self::assertSame($expected, $range[$bound]?->format('Y-m-d H:i:s.u'));
        self::assertSame(date_default_timezone_get(), $range[$bound]->getTimezone()->getName());
    }

    public function testDateRangeConvertsOffsets(): void
    {
        $range = AdminQueryFilters::dateRange(['createdAt' => ['before' => '2026-06-30T00:00:00+09:00']], 'createdAt');

        self::assertEquals(new \DateTimeImmutable('2026-06-29T15:00:00Z'), $range['before'] ?? null);
    }
}
