<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Listing;

/**
 * Filters given in a request body for a listing (not a query string): each one must be declared by the listing
 * (AdminListingInterface::getFilters()) and shaped as a query parameter (a string, a list of strings, or a map of
 * strings for `dateRange` and `map`). `page`, `itemsPerPage` and `dryRun` are dropped, empty values ignored.
 * Normalized filters are sorted by name, scalars as strings, as the listing reads a query string.
 *
 * @experimental the contract may still change
 */
final class AdminListingFilters
{
    private const array DROPPED_PARAMETERS = ['page', 'itemsPerPage', 'dryRun'];

    /**
     * @param list<AdminListingFilter> $declared
     * @param array<mixed>             $input
     *
     * @return array{array<string, string|array<string>>, array<string, string>} normalized filters, and errors by
     *                                                                           property path
     */
    public static function normalize(array $declared, array $input): array
    {
        $declared = array_column(array_map(fn (AdminListingFilter $filter) => ['name' => $filter->name, 'filter' => $filter], $declared), 'filter', 'name');
        $filters = [];
        $errors = [];
        foreach ($input as $name => $value) {
            $name = (string) $name;
            if (\in_array($name, self::DROPPED_PARAMETERS, true) || [] === $value || null === $value) {
                continue;
            }
            $filter = $declared[$name] ?? null;
            if (null === $filter) {
                $errors['filters['.$name.']'] = \sprintf('This listing has no "%s" filter.', $name);
                continue;
            }
            $normalized = self::normalizeFilter($filter, $value);
            if (null === $normalized) {
                $errors['filters['.$name.']'] = \sprintf('This value does not fit a "%s" filter.', $filter->type);
                continue;
            }
            $filters[$name] = $normalized;
        }
        foreach ($declared as $name => $filter) {
            if ($filter->required && !isset($filters[$name])) {
                $errors['filters['.$name.']'] = 'This filter is required.';
            }
        }
        ksort($filters, \SORT_STRING);

        return [$filters, $errors];
    }

    /**
     * @return string|array<string>|null null when the value has not the shape of the filter type
     */
    private static function normalizeFilter(AdminListingFilter $filter, mixed $value): string|array|null
    {
        switch ($filter->type) {
            case 'strings':
            case 'ids':
            case 'enums':
                if (!\is_array($value)) {
                    $value = [$value];
                }

                return array_is_list($value) ? self::strings($value) : null;
            case 'dateRange':
            case 'map':
                $keys = 'dateRange' === $filter->type ? ['after', 'before'] : $filter->values;
                if (!\is_array($value) || array_is_list($value) || ([] !== $keys && [] !== array_diff(array_keys($value), $keys))) {
                    return null;
                }

                return self::strings($value);
            default:
                return self::scalar($value);
        }
    }

    /**
     * @param array<mixed> $values
     *
     * @return array<string>|null
     */
    private static function strings(array $values): ?array
    {
        $strings = array_map(self::scalar(...), $values);

        return \in_array(null, $strings, true) ? null : $strings;
    }

    private static function scalar(mixed $value): ?string
    {
        return match (true) {
            \is_string($value) => $value,
            \is_bool($value) => $value ? 'true' : 'false',
            \is_int($value), \is_float($value) => (string) $value,
            default => null,
        };
    }
}
