<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\CustomForm;

/**
 * How long the answers of a custom form are kept, as an ISO 8601 duration stored on the custom form.
 */
enum CustomFormRetentionTime: string
{
    case OneWeek = 'P7D';
    case TwoWeeks = 'P14D';
    case OneMonth = 'P1M';
    case ThreeMonths = 'P3M';
    case SixMonths = 'P6M';
    case OneYear = 'P1Y';
    case TwoYears = 'P2Y';

    public function label(): string
    {
        return 'customForm.retentionTime.'.match ($this) {
            self::OneWeek => 'one_week',
            self::TwoWeeks => 'two_weeks',
            self::OneMonth => 'one_month',
            self::ThreeMonths => 'three_months',
            self::SixMonths => 'six_months',
            self::OneYear => 'one_year',
            self::TwoYears => 'two_years',
        };
    }

    /**
     * @return array<string, self> retention times by translation label
     */
    public static function choices(): array
    {
        return array_combine(array_map(static fn (self $case) => $case->label(), self::cases()), self::cases());
    }
}
