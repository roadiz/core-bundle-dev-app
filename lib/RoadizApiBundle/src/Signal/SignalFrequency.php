<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Signal;

/**
 * How often a signal is evaluated by `api:signals:evaluate`.
 */
enum SignalFrequency: string
{
    case HOURLY = 'hourly';
    case DAILY = 'daily';
    case WEEKLY = 'weekly';

    /**
     * Length of the period, in minutes.
     */
    public function minutes(): int
    {
        return match ($this) {
            self::HOURLY => 60,
            self::DAILY => 1440,
            self::WEEKLY => 10080,
        };
    }

    /**
     * Next evaluation after $date, on the minute `$slot` (modulo the period) of each period counted from the Unix
     * epoch: within one period after $date, never drifting. Signals given different slots (their id) are spread
     * over the period instead of all being due at once.
     */
    public function nextRunAfter(\DateTimeImmutable $date, int $slot = 0): \DateTimeImmutable
    {
        $period = $this->minutes() * 60;
        $offset = ($slot % $this->minutes()) * 60;
        $timestamp = $date->getTimestamp();

        return $date->setTimestamp($timestamp - (($timestamp - $offset) % $period + $period) % $period + $period);
    }
}
