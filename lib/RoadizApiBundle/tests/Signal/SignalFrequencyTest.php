<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Signal;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\ApiBundle\Signal\SignalFrequency;

final class SignalFrequencyTest extends TestCase
{
    /**
     * The next run falls on the slot of the signal within the next period, without drifting, so signals of the same
     * frequency are spread over the period.
     */
    public function testNextRunIsOnTheSlotWithinOnePeriod(): void
    {
        $date = new \DateTimeImmutable('2026-12-13 10:30:00 UTC');

        self::assertEquals(new \DateTimeImmutable('2026-12-13 11:00:00 UTC'), SignalFrequency::HOURLY->nextRunAfter($date));
        self::assertEquals(new \DateTimeImmutable('2026-12-13 10:47:00 UTC'), SignalFrequency::HOURLY->nextRunAfter($date, 47));
        self::assertEquals(new \DateTimeImmutable('2026-12-13 11:07:00 UTC'), SignalFrequency::HOURLY->nextRunAfter($date, 127));
        // On the slot itself: one period later.
        self::assertEquals(new \DateTimeImmutable('2026-12-13 11:30:00 UTC'), SignalFrequency::HOURLY->nextRunAfter($date, 30));
        self::assertEquals(new \DateTimeImmutable('2026-12-14 00:07:00 UTC'), SignalFrequency::DAILY->nextRunAfter($date, 7));
        self::assertEquals(new \DateTimeImmutable('2026-12-13 23:59:00 UTC'), SignalFrequency::DAILY->nextRunAfter($date, 1439));

        foreach (SignalFrequency::cases() as $frequency) {
            foreach ([1, 2, 1000, 99991] as $slot) {
                $next = $frequency->nextRunAfter($date, $slot);
                self::assertGreaterThan($date, $next);
                self::assertLessThanOrEqual($frequency->minutes() * 60, $next->getTimestamp() - $date->getTimestamp());
                // Deterministic: the run after the next one is exactly one period later.
                self::assertSame($frequency->minutes() * 60, $frequency->nextRunAfter($next, $slot)->getTimestamp() - $next->getTimestamp());
            }
        }
        self::assertNotEquals(SignalFrequency::DAILY->nextRunAfter($date, 1), SignalFrequency::DAILY->nextRunAfter($date, 2));
    }
}
