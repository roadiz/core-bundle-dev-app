<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Parsing of admin collection filters (`$context['filters']`): an invalid value is a 400.
 */
final class AdminQueryFilters
{
    /**
     * @param array<string, mixed> $query
     */
    public static function string(array $query, string $name): ?string
    {
        $value = $query[$name] ?? null;
        if (null !== $value && !\is_string($value)) {
            throw new BadRequestHttpException(\sprintf('"%s" must be a string.', $name));
        }
        $value = null !== $value ? trim($value) : null;

        return '' !== $value ? $value : null;
    }

    /**
     * A filter given once (`status=draft`) or several times (`status[]=draft&status[]=pending`).
     *
     * @param array<string, mixed> $query
     *
     * @return non-empty-list<string>|null
     */
    public static function strings(array $query, string $name): ?array
    {
        $values = $query[$name] ?? null;
        if (\is_string($values)) {
            $values = [$values];
        }
        if (null !== $values && (!\is_array($values) || !array_is_list($values) || [] !== array_filter($values, fn (mixed $value) => !\is_string($value)))) {
            throw new BadRequestHttpException(\sprintf('"%s" must be a string or a list of strings.', $name));
        }
        $values = array_values(array_filter(array_map(trim(...), $values ?? []), fn (string $value) => '' !== $value));

        return [] !== $values ? $values : null;
    }

    /**
     * Locales (`locale[]=fr&locale[]=en` or `locale=fr`), each one of `$known`.
     *
     * @param array<string, mixed> $query
     * @param array<string>        $known
     *
     * @return non-empty-list<string>|null
     */
    public static function locales(array $query, array $known): ?array
    {
        $locales = self::strings($query, 'locale');
        $unknown = array_diff($locales ?? [], $known);
        if ([] !== $unknown) {
            throw new BadRequestHttpException(\sprintf('Unknown locale "%s", see /api/admin/translations.', implode('", "', $unknown)));
        }

        return $locales;
    }

    /**
     * Translation id of a locale parameter, null without it (400 when unknown).
     *
     * @param array<string, mixed> $query
     */
    public static function translationId(array $query, string $name, TranslationRepository $translations): ?int
    {
        if (null === $locale = self::string($query, $name)) {
            return null;
        }
        $translation = $translations->findOneBy(['locale' => $locale])
            ?? throw new BadRequestHttpException(\sprintf('Unknown locale "%s", see /api/admin/translations.', $locale));

        return (int) $translation->getId();
    }

    /**
     * Node statuses by label (`status[]=draft&status[]=published`).
     *
     * @param array<string, mixed> $query
     *
     * @return non-empty-list<NodeStatus>|null
     */
    public static function nodeStatuses(array $query, string $name = 'status'): ?array
    {
        $labels = self::strings($query, $name);

        return null !== $labels ? array_map(
            fn (string $label) => NodeStatus::tryFrom(NodeStatus::allLabelsAndValues()[$label] ?? 0)
                ?? throw new BadRequestHttpException(\sprintf('Unknown status "%s".', $label)),
            $labels,
        ) : null;
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<array-key, mixed>
     */
    public static function map(array $query, string $name): array
    {
        $value = $query[$name] ?? [];
        if (!\is_array($value)) {
            throw new BadRequestHttpException(\sprintf('"%s" must be a map, e.g. %s[key]=value.', $name, $name));
        }

        return $value;
    }

    /**
     * Bounds of a date range, both included, in the time zone of the server: Doctrine binds dates as they are, without
     * converting them. A `before` date without time (`YYYY-MM-DD`) is the end of that day, without the fraction a
     * DATETIME column would round up.
     *
     * @param array<string, mixed> $query
     *
     * @return array{after?: \DateTimeImmutable, before?: \DateTimeImmutable}
     */
    public static function dateRange(array $query, string $name): array
    {
        $range = [];
        foreach (self::map($query, $name) as $bound => $value) {
            if (!\in_array($bound, ['after', 'before'], true) || !\is_string($value)) {
                throw new BadRequestHttpException(\sprintf('"%s" accepts "after" and "before" dates.', $name));
            }
            try {
                $date = (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
                $range[$bound] = 'before' === $bound && 1 === preg_match('/^\s*\d{4}-\d{2}-\d{2}\s*$/', $value) ? $date->setTime(23, 59, 59) : $date;
            } catch (\Exception) {
                throw new BadRequestHttpException(\sprintf('"%s[%s]" must be a date.', $name, $bound));
            }
        }

        return $range;
    }

    /**
     * @param array<string, mixed> $query
     */
    public static function boolean(array $query, string $name): ?bool
    {
        return match (self::string($query, $name)) {
            null => null,
            'true', '1' => true,
            'false', '0' => false,
            default => throw new BadRequestHttpException(\sprintf('"%s" must be a boolean.', $name)),
        };
    }

    /**
     * `order[field]=asc|desc`, fields limited to the given ones.
     *
     * @template T of string
     *
     * @param array<string, mixed> $query
     * @param list<T>              $fields
     *
     * @return array<T, 'ASC'|'DESC'>
     */
    public static function order(array $query, array $fields, string $label): array
    {
        $order = [];
        foreach (self::map($query, 'order') as $field => $direction) {
            if (!\in_array($field, $fields, true) || !\is_string($direction) || !\in_array(strtoupper($direction), ['ASC', 'DESC'], true)) {
                throw new BadRequestHttpException(\sprintf('%s can be ordered by %s, "asc" or "desc".', $label, implode(', ', $fields)));
            }
            $order[$field] = 'DESC' === strtoupper($direction) ? 'DESC' : 'ASC';
        }

        return $order;
    }

    /**
     * An integer between `$min` and `$max` (at most 6 digits, no leading zero), `$default` when absent.
     *
     * @param array<mixed> $query
     */
    public static function integer(array $query, string $name, int $default, int $min, int $max): int
    {
        $value = $query[$name] ?? null;
        if (null === $value) {
            return $default;
        }
        if (!\is_string($value) || 1 !== preg_match('/^(0|[1-9]\d{0,5})$/', $value) || (int) $value < $min || (int) $value > $max) {
            throw new BadRequestHttpException(\sprintf('"%s" must be an integer between %d and %d.', $name, $min, $max));
        }

        return (int) $value;
    }

    public static function id(string $value): int
    {
        if (1 !== preg_match('/^[1-9]\d*$/', $value)) {
            throw new BadRequestHttpException(\sprintf('"%s" is not an id.', $value));
        }

        return (int) $value;
    }

    /**
     * Item id of a URI variable, null when it is not an id (404).
     */
    public static function itemId(mixed $id): ?int
    {
        return \is_int($id) || (\is_string($id) && ctype_digit($id)) ? (int) $id : null;
    }
}
