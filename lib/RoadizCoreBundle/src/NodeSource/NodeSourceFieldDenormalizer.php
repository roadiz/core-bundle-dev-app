<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\NodeSource;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodesSourcesDocuments;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Explorer\ExplorerItemInterface;
use RZ\Roadiz\CoreBundle\Explorer\ExplorerProviderInterface;
use RZ\Roadiz\CoreBundle\Explorer\ExplorerProviderLocator;
use RZ\Roadiz\CoreBundle\NodeSource\Exception\InvalidFieldValueException;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodeRepository;
use RZ\Roadiz\CoreBundle\Repository\CustomFormRepository;
use RZ\Roadiz\CoreBundle\Repository\DocumentRepository;
use RZ\Roadiz\CoreBundle\Repository\NodesSourcesDocumentsRepository;

/**
 * Converts node-source field values, driven by the node-type field definition.
 *
 * - denormalize() accepts a JSON value or its PHP form, and returns the value the node-source stores: a string,
 *   bool, int, canonical numeric string (decimal), \DateTime, list of strings (multiple) or array (geographic
 *   coordinates, collection) for column fields; documents as a list of
 *   `{document: Document, hotspot: ?array, imageCropAlignment: ?string}`; nodes, custom forms and many-to-many
 *   entities as ordered lists; a many-to-one entity or null; provider item ids. Unknown references are refused.
 * - current() reads the stored value of a node-source in the same form (nodes in the trash included).
 * - normalize() turns such a value into JSON-compatible data to compare (ids for references, ATOM dates in the
 *   default time zone, provider ids as strings).
 *
 * Only value types and references are checked here; the field rules are NodeSourceFieldRules.
 */
final readonly class NodeSourceFieldDenormalizer
{
    /** Field types without a value of their own (children are nodes) or that are never generated. */
    public const array UNSTORED_TYPES = [
        FieldType::CHILDREN_T,
        FieldType::PASSWORD_T,
        FieldType::USER_T,
        FieldType::RADIO_GROUP_T,
        FieldType::CHECK_GROUP_T,
    ];

    public function __construct(
        private ManagerRegistry $managerRegistry,
        private AllStatusesNodeRepository $allStatusesNodeRepository,
        private DocumentRepository $documentRepository,
        private CustomFormRepository $customFormRepository,
        private NodesSourcesDocumentsRepository $nodesSourcesDocumentsRepository,
        private ExplorerProviderLocator $explorerProviderLocator,
    ) {
    }

    /**
     * @throws InvalidFieldValueException when the value has a wrong type, references an unknown item or when the
     *                                    field type cannot be written
     */
    public function denormalize(NodeTypeField $field, mixed $value): mixed
    {
        return match ($field->getType()) {
            FieldType::STRING_T, FieldType::TEXT_T, FieldType::MARKDOWN_T, FieldType::RICHTEXT_T, FieldType::CSS_T,
            FieldType::EMAIL_T, FieldType::COLOUR_T, FieldType::COUNTRY_T, FieldType::ENUM_T, FieldType::JSON_T,
            FieldType::YAML_T => $this->string($value),
            FieldType::BOOLEAN_T => $this->boolean($value),
            FieldType::INTEGER_T => $this->integer($value),
            FieldType::DECIMAL_T => $this->decimal($value),
            FieldType::DATETIME_T => $this->dateTime($value, false),
            FieldType::DATE_T => $this->dateTime($value, true),
            FieldType::MULTIPLE_T => null === $value ? null : array_map(
                fn (mixed $item): string => \is_string($item) ? $item : throw self::wrongType('string'),
                $this->list($value),
            ),
            FieldType::GEOTAG_T, FieldType::MULTI_GEOTAG_T => $this->geoJson($value),
            FieldType::COLLECTION_T => null === $value || \is_array($value) ? $value : throw self::wrongType('array'),
            FieldType::DOCUMENTS_T => array_map($this->document(...), $this->list($value)),
            FieldType::NODES_T => array_map(
                fn (mixed $item): Node => $this->reference($item, Node::class, $this->allStatusesNodeRepository->find(...)),
                $this->list($value),
            ),
            FieldType::CUSTOM_FORMS_T => array_map(
                fn (mixed $item): CustomForm => $this->reference($item, CustomForm::class, $this->customFormRepository->find(...)),
                $this->list($value),
            ),
            FieldType::MANY_TO_MANY_T => array_map(
                fn (mixed $item): object => $this->entity($field, $item),
                $this->list($value),
            ),
            FieldType::MANY_TO_ONE_T => null === $value || '' === $value ? null : $this->entity($field, $value),
            FieldType::SINGLE_PROVIDER_T => null === $value || '' === $value ? null : $this->providerIds($field, [$value])[0],
            FieldType::MULTI_PROVIDER_T => $this->providerIds($field, $this->list($value)),
            default => throw new InvalidFieldValueException('This field was not expected.'),
        };
    }

    /**
     * The stored value, in the form denormalize() returns.
     */
    public function current(NodesSources $source, NodeTypeField $field): mixed
    {
        if (\in_array($field->getType(), self::UNSTORED_TYPES, true)) {
            return null;
        }

        return match ($field->getType()) {
            FieldType::DOCUMENTS_T => array_map(
                fn (NodesSourcesDocuments $usage): array => [
                    'document' => $usage->getDocument(),
                    'hotspot' => $usage->getHotspot(),
                    'imageCropAlignment' => $usage->getImageCropAlignment(),
                ],
                $this->nodesSourcesDocumentsRepository->findByNodesSourcesAndFieldName($source, $field->getName()),
            ),
            FieldType::NODES_T => $this->allStatusesNodeRepository->findByNodeAndField($source->getNode(), $field),
            FieldType::CUSTOM_FORMS_T => $this->customFormRepository->findByNodeAndFieldName($source->getNode(), $field->getName()),
            FieldType::MANY_TO_MANY_T => $this->list($source->{$field->getGetterName()}()),
            FieldType::DECIMAL_T => null === ($value = $source->{$field->getGetterName()}()) ? null : $this->decimal($value),
            default => $source->{$field->getGetterName()}(),
        };
    }

    /**
     * A value in the form denormalize() returns, as JSON-compatible data.
     */
    public function normalize(NodeTypeField $field, mixed $value): mixed
    {
        return match ($field->getType()) {
            FieldType::DOCUMENTS_T => array_map(
                fn (array $item): array => [
                    'document' => self::id($item['document']),
                    'hotspot' => $item['hotspot'],
                    'imageCropAlignment' => $item['imageCropAlignment'],
                ],
                $this->list($value),
            ),
            FieldType::NODES_T, FieldType::CUSTOM_FORMS_T, FieldType::MANY_TO_MANY_T => array_map(self::id(...), $this->list($value)),
            FieldType::MANY_TO_ONE_T => null === $value ? null : self::id($value),
            // In the default time zone, as stored: a same instant given in another time zone is the same value.
            FieldType::DATETIME_T, FieldType::DATE_T => $value instanceof \DateTimeInterface
                ? \DateTimeImmutable::createFromInterface($value)
                    ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
                    ->format(\DateTimeInterface::ATOM)
                : null,
            // Provider ids are stored as given: "12" and 12 are the same item.
            FieldType::SINGLE_PROVIDER_T => \is_scalar($value) && '' !== $value ? (string) $value : null,
            FieldType::MULTI_PROVIDER_T => array_map(fn (mixed $id) => \is_scalar($id) ? (string) $id : $id, $this->list($value)),
            FieldType::GEOTAG_T, FieldType::MULTI_GEOTAG_T => $this->geoJson($value),
            default => $value,
        };
    }

    private function string(mixed $value): ?string
    {
        return null === $value || \is_string($value) ? $value : throw self::wrongType('string');
    }

    private function boolean(mixed $value): bool
    {
        return null === $value ? false : (\is_bool($value) ? $value : throw self::wrongType('bool'));
    }

    private function integer(mixed $value): ?int
    {
        return match (true) {
            null === $value, \is_int($value) => $value,
            \is_string($value) && 1 === preg_match('#^-?\d+$#', $value) => (int) $value,
            default => throw self::wrongType('int'),
        };
    }

    /**
     * Decimals are stored as DECIMAL(18,3): canonical numeric string rounded to 3 decimals, without trailing
     * zeros, so that a stored "12.500" equals a submitted 12.5. More than 15 integer digits do not fit.
     */
    private function decimal(mixed $value): ?string
    {
        if (null === $value || '' === $value) {
            return null;
        }
        $string = match (true) {
            \is_int($value) => (string) $value,
            \is_float($value) && is_finite($value) => sprintf('%.3F', $value),
            \is_string($value) => $value,
            default => throw self::wrongType('numeric'),
        };
        if (1 !== preg_match('#^(-?)(\d*)(?:\.(\d*))?$#', $string, $matches) || '' === $matches[2].($matches[3] ?? '')) {
            throw self::wrongType('numeric');
        }
        $integer = ltrim($matches[2], '0');
        $fraction = $matches[3] ?? '';
        if (\strlen($integer) > 15) {
            throw new InvalidFieldValueException('This value is not valid.');
        }
        // Rounded half up in thousandths: at most 18 digits, which an int holds.
        $thousandths = (int) ($integer.str_pad(substr($fraction, 0, 3), 3, '0'));
        if ((int) ($fraction[3] ?? '0') >= 5) {
            ++$thousandths;
        }
        if ($thousandths >= 10 ** 18) {
            throw new InvalidFieldValueException('This value is not valid.');
        }
        $string = rtrim(rtrim(sprintf('%d.%03d', intdiv($thousandths, 1000), $thousandths % 1000), '0'), '.');

        return '0' === $string ? '0' : $matches[1].$string;
    }

    /**
     * Date-times are converted to the default time zone, as their column stores no time zone; dates keep their
     * calendar day, at midnight in the default time zone.
     */
    private function dateTime(mixed $value, bool $dateOnly): ?\DateTime
    {
        if (null === $value || '' === $value) {
            return null;
        }
        $dateTime = match (true) {
            $value instanceof \DateTimeInterface => \DateTime::createFromInterface($value),
            \is_string($value) => $this->parseDateTime($value),
            default => throw self::wrongType('string'),
        };
        $timeZone = new \DateTimeZone(date_default_timezone_get());

        return $dateOnly
            ? new \DateTime($dateTime->format('Y-m-d'), $timeZone)
            : $dateTime->setTimezone($timeZone);
    }

    private function parseDateTime(string $value): \DateTime
    {
        // An existing absolute date, optionally with time and time zone: no relative format such as "now" or
        // "+1 day", no date such as "2024-02-30" that would roll over.
        $parsed = date_parse($value);
        if (
            0 !== $parsed['error_count']
            || 0 !== $parsed['warning_count']
            || false === $parsed['year'] || false === $parsed['month'] || false === $parsed['day']
            || isset($parsed['relative'])
            || !checkdate($parsed['month'], $parsed['day'], $parsed['year'])
        ) {
            throw new InvalidFieldValueException('This value is not a valid datetime.');
        }

        return new \DateTime($value);
    }

    /**
     * @return array<mixed>|null
     */
    private function geoJson(mixed $value): ?array
    {
        if (null === $value || '' === $value) {
            return null;
        }
        if (\is_string($value)) {
            try {
                $value = json_decode($value, true, flags: \JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw self::wrongType('array');
            }
        } elseif ($value instanceof \stdClass) {
            // The back-office GeoJSON field decodes objects.
            $value = json_decode(json_encode($value, \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);
        }

        return null === $value || \is_array($value) ? $value : throw self::wrongType('array');
    }

    /**
     * @return array{document: Document, hotspot: array<mixed>|null, imageCropAlignment: string|null}
     */
    private function document(mixed $item): array
    {
        if (!\is_array($item)) {
            $item = ['document' => $item];
        }
        $hotspot = $item['hotspot'] ?? null;
        if (\is_string($hotspot)) {
            try {
                $hotspot = '' === $hotspot ? null : json_decode($hotspot, true, flags: \JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw self::wrongType('array');
            }
        }
        $imageCropAlignment = $item['imageCropAlignment'] ?? null;

        return [
            'document' => $this->reference($item['document'] ?? null, Document::class, $this->documentRepository->find(...)),
            'hotspot' => null === $hotspot || \is_array($hotspot) ? $hotspot : throw self::wrongType('array'),
            'imageCropAlignment' => match (true) {
                null === $imageCropAlignment, '' === $imageCropAlignment => null,
                \is_string($imageCropAlignment) => $imageCropAlignment,
                default => throw self::wrongType('string'),
            },
        ];
    }

    /**
     * @template T of object
     *
     * @param class-string<T>             $class
     * @param \Closure(int|string): mixed $find
     *
     * @return T
     */
    private function reference(mixed $value, string $class, \Closure $find): object
    {
        if ($value instanceof $class) {
            return $value;
        }
        if (!\is_int($value) && !(\is_string($value) && '' !== $value)) {
            throw self::wrongType('int');
        }
        $entity = $find($value);

        return $entity instanceof $class ? $entity : throw new InvalidFieldValueException('This value is not valid.');
    }

    /**
     * A many-to-many or many-to-one target entity, of the field configured class.
     */
    private function entity(NodeTypeField $field, mixed $value): object
    {
        $class = ltrim((string) ($field->getDefaultValuesAsArray()['classname'] ?? ''), '\\');
        if (!class_exists($class)) {
            throw new \LogicException(sprintf('Field "%s" has no entity class configured.', $field->getName()));
        }

        return $this->reference($value, $class, fn (int|string $id) => $this->managerRegistry->getRepository($class)->find($id));
    }

    /**
     * @param list<mixed> $ids
     *
     * @return list<int|string>
     */
    private function providerIds(NodeTypeField $field, array $ids): array
    {
        $ids = array_map(
            fn (mixed $id): int|string => \is_int($id) || (\is_string($id) && '' !== $id) ? $id : throw self::wrongType('int'),
            $ids,
        );
        if ([] === $ids) {
            return [];
        }
        $class = ExplorerProviderLocator::resolveClass((string) ($field->getDefaultValuesAsArray()['classname'] ?? ''));
        if (!is_a($class, ExplorerProviderInterface::class, true)) {
            throw new \LogicException(sprintf('Field "%s" has no explorer provider configured.', $field->getName()));
        }
        $found = array_map(
            fn (ExplorerItemInterface $item): string => (string) $item->getId(),
            array_filter(
                $this->explorerProviderLocator->getProvider($class)->getItemsById($ids),
                fn (mixed $item) => $item instanceof ExplorerItemInterface,
            ),
        );
        foreach ($ids as $id) {
            if (!\in_array((string) $id, $found, true)) {
                throw new InvalidFieldValueException('This value is not valid.');
            }
        }

        return $ids;
    }

    /**
     * @return list<mixed>
     */
    private function list(mixed $value): array
    {
        return match (true) {
            null === $value => [],
            is_iterable($value) => array_values([...$value]),
            default => throw self::wrongType('array'),
        };
    }

    private static function id(mixed $entity): mixed
    {
        $id = \is_object($entity) && method_exists($entity, 'getId') ? $entity->getId() : null;

        return $id instanceof \Stringable ? (string) $id : $id;
    }

    private static function wrongType(string $type): InvalidFieldValueException
    {
        return new InvalidFieldValueException('This value should be of type {{ type }}.', ['{{ type }}' => $type]);
    }
}
