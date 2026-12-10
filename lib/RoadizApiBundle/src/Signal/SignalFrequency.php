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

    public function nextRunAfter(\DateTimeImmutable $date): \DateTimeImmutable
    {
        return $date->modify(match ($this) {
            self::HOURLY => '+1 hour',
            self::DAILY => '+1 day',
            self::WEEKLY => '+1 week',
        });
    }
}
