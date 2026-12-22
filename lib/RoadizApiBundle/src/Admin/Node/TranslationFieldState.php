<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Node;

/**
 * State of a field value between two translations of a node (translation diff,
 * `missing_translations` report): `empty` (in both), `emptyFrom`, `emptyTo`, `identical` (filled
 * with the same value: likely untranslated when the field is translatable) or `different`.
 *
 * @internal
 */
final readonly class TranslationFieldState
{
    public const string EMPTY = 'empty';
    public const string EMPTY_FROM = 'emptyFrom';
    public const string EMPTY_TO = 'emptyTo';
    public const string IDENTICAL = 'identical';
    public const string DIFFERENT = 'different';

    public static function of(mixed $from, mixed $to): string
    {
        $from = self::comparable($from);
        $to = self::comparable($to);

        return match (true) {
            self::isEmpty($from) && self::isEmpty($to) => self::EMPTY,
            self::isEmpty($from) => self::EMPTY_FROM,
            self::isEmpty($to) => self::EMPTY_TO,
            $from === $to => self::IDENTICAL,
            default => self::DIFFERENT,
        };
    }

    /**
     * A field value as compared: relations (`{id, label, accessible}`) by id, as the label of a
     * document depends on the locale; text trimmed; dates by their ISO 8601 string.
     */
    private static function comparable(mixed $value): mixed
    {
        $reference = fn (mixed $item): mixed => \is_array($item) && \array_key_exists('accessible', $item) ? $item['id'] ?? null : $item;

        return match (true) {
            \is_string($value) => trim($value),
            $value instanceof \DateTimeInterface => $value->format(\DateTimeInterface::ATOM),
            \is_array($value) && array_is_list($value) => array_map($reference, $value),
            default => $reference($value),
        };
    }

    private static function isEmpty(mixed $value): bool
    {
        return null === $value || '' === $value || [] === $value;
    }
}
