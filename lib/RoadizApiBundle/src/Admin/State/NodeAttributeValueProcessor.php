<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\DeleteOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use RZ\Roadiz\ApiBundle\Admin\Node\AdminNodeNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNode;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeAttributeInput;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminPlacementInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\AttributeValue;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Model\AttributeInterface;
use RZ\Roadiz\CoreBundle\Model\PositionPlacement;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Node\AttributeValueInput;
use RZ\Roadiz\CoreBundle\Node\NodeAttributeManager;
use RZ\Roadiz\CoreBundle\Repository\AttributeRepository;
use RZ\Roadiz\CoreBundle\Repository\RealmRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * `/api/admin/nodes/{id}/attribute_values`: NodeAttributeManager, which votes EDIT_ATTRIBUTE and validates each value.
 * `POST` adds an attribute (201 with the node), `PATCH …/{attributeValue}` sets or resets its value in several
 * translations and its realm in one transaction, `POST …/{attributeValue}/move` moves it among the values of the node
 * (200 with the node), `DELETE …/{attributeValue}` removes it (204). The attribute value is looked up among those of the
 * node (else 404). See AdminDryRun.
 *
 * @implements ProcessorInterface<AdminNode|AdminNodeAttributeInput|AdminPlacementInput, AdminNode|JsonResponse|null>
 *
 * @internal
 */
final readonly class NodeAttributeValueProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private NodeAttributeManager $attributeManager,
        private AttributeRepository $attributeRepository,
        private RealmRepository $realmRepository,
        private TranslationRepository $translationRepository,
        private TransactionRunner $transactionRunner,
        private AdminNodeNormalizer $normalizer,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminNode|JsonResponse|null
    {
        $previous = $context['previous_data'] ?? $data;
        $request = $context['request'] ?? null;
        if (!$previous instanceof AdminNode || !$request instanceof Request) {
            throw new \LogicException(\sprintf('Expected %s.', AdminNode::class));
        }
        $actor = $this->adminAuthentication->getActor();
        $node = $previous->getEntity();
        $item = fn (): AdminNode => $this->normalizer->toResource($node, true, null, $this->normalizer->ancestors($node, null));

        if ($data instanceof AdminNodeAttributeInput) {
            $attribute = $this->attributeRepository->find($data->attribute)
                ?? throw new NotFoundHttpException(\sprintf('Attribute %d not found.', $data->attribute));

            return AdminDryRun::run(
                $context,
                fn () => $this->attributeManager->checkAdd($actor, $node, $attribute),
                function () use ($actor, $node, $attribute, $item): AdminNode {
                    $this->attributeManager->add($actor, $node, $attribute);

                    return $item();
                },
            );
        }

        $attributeValue = $this->find($node, $request->attributes->get('attributeValue'))
            ?? throw new NotFoundHttpException('Attribute value not found.');

        if ($data instanceof AdminPlacementInput) {
            $placement = $this->placement($node, $data);

            return AdminDryRun::run(
                $context,
                fn () => $this->attributeManager->checkMove($actor, $attributeValue, $placement),
                function () use ($actor, $attributeValue, $placement, $item): AdminNode {
                    $this->attributeManager->move($actor, $attributeValue, $placement);

                    return $item();
                },
            );
        }

        if ($operation instanceof DeleteOperationInterface) {
            return AdminDryRun::run(
                $context,
                fn () => $this->attributeManager->checkDelete($actor, $attributeValue),
                function () use ($actor, $attributeValue): null {
                    $this->attributeManager->delete($actor, $attributeValue);

                    return null;
                },
            );
        }

        $entries = $this->entries($attributeValue, AdminMergePatch::body($request));

        return AdminDryRun::run(
            $context,
            fn () => $this->check($actor, $attributeValue, $entries),
            function () use ($actor, $attributeValue, $entries, $item): AdminNode {
                $this->check($actor, $attributeValue, $entries)->throwIfInvalid($entries);
                $this->transactionRunner->run(function () use ($actor, $attributeValue, $entries): void {
                    foreach ($entries as [$translation, $input]) {
                        if (null === $input) {
                            $this->attributeManager->reset($actor, $attributeValue, $translation);
                        } else {
                            $this->attributeManager->setValue($actor, $attributeValue, $translation, $input);
                        }
                    }
                });

                return $item();
            },
        );
    }

    /**
     * Each translation to change, with its value and the realm (null to reset its value), from the merge-patch.
     *
     * @param array<string, mixed> $patch
     *
     * @return list<array{Translation, AttributeValueInput|null}>
     *
     * @throws ValidationException when a locale is unknown or a value does not fit the attribute type
     */
    private function entries(AttributeValue $attributeValue, array $patch): array
    {
        $realm = \array_key_exists('realm', $patch) ? $this->realm($patch['realm']) : $attributeValue->getRealm();
        $values = $patch['values'] ?? [];
        if (!\is_array($values) || ([] !== $values && array_is_list($values))) {
            throw new BadRequestHttpException('`values` must be a JSON object, by locale.');
        }

        $entries = [];
        $violations = new ConstraintViolationList();
        foreach ($values as $locale => $value) {
            $path = 'values.'.$locale;
            $translation = $this->translationRepository->findOneBy(['locale' => (string) $locale]);
            if (!$translation instanceof Translation) {
                $violations->add(new ConstraintViolation(\sprintf('Unknown locale "%s", see /api/admin/translations.', $locale), null, [], $patch, $path, $locale));
                continue;
            }
            if (null === $value) {
                $entries[] = [$translation, null];
                continue;
            }
            $typed = self::typed($attributeValue->getType(), $value);
            if (null === $typed) {
                $violations->add(new ConstraintViolation('This value does not fit the attribute type.', null, [], $patch, $path, $value));
                continue;
            }
            $entries[] = [$translation, new AttributeValueInput($typed, $realm)];
        }
        if ($violations->count() > 0) {
            throw new ValidationException($violations);
        }

        // The realm alone is saved with an unchanged value, first: a reset never changes it.
        $setsValue = array_filter($entries, fn (array $entry) => null !== $entry[1]);
        if ([] === $setsValue && $realm?->getId() !== $attributeValue->getRealm()?->getId()) {
            $current = $attributeValue->getAttributeValueTranslations()->first() ?: null;
            $translation = $current?->getTranslation() ?? $this->translationRepository->findDefault();
            if (!$translation instanceof Translation) {
                throw new \LogicException('No default translation.');
            }
            array_unshift($entries, [$translation, new AttributeValueInput($current?->getValue(), $realm)]);
        }

        return $entries;
    }

    /**
     * The checks of every entry, violations by `values.{locale}`.
     *
     * @param list<array{Translation, AttributeValueInput|null}> $entries
     */
    private function check(Actor $actor, AttributeValue $attributeValue, array $entries): CheckResult
    {
        $violations = new ConstraintViolationList();
        $changes = [];
        foreach ($entries as [$translation, $input]) {
            $result = null === $input
                ? $this->attributeManager->checkReset($actor, $attributeValue, $translation)
                : $this->attributeManager->checkValue($actor, $attributeValue, $translation, $input);
            foreach ($result->violations as $violation) {
                $violations->add(new ConstraintViolation(
                    $violation->getMessage(),
                    $violation->getMessageTemplate(),
                    $violation->getParameters(),
                    $violation->getRoot(),
                    'values.'.$translation->getLocale(),
                    $violation->getInvalidValue(),
                    $violation->getPlural(),
                    $violation->getCode(),
                ));
            }
            $changes = [...$changes, ...$result->changes];
        }

        return new CheckResult($violations, $changes);
    }

    private function realm(mixed $id): ?RealmInterface
    {
        if (null === $id) {
            return null;
        }
        if (!\is_int($id)) {
            throw new BadRequestHttpException('`realm` must be a realm id or null.');
        }

        return $this->realmRepository->find($id) ?? throw new NotFoundHttpException(\sprintf('Realm %d not found.', $id));
    }

    private function placement(Node $node, AdminPlacementInput $data): PositionPlacement
    {
        if (!\in_array($data->position, [PositionPlacement::BEFORE, PositionPlacement::AFTER], true)) {
            return PositionPlacement::FIRST === $data->position ? PositionPlacement::first() : PositionPlacement::last();
        }
        $sibling = $this->find($node, $data->sibling);
        if (null === $sibling) {
            throw new ValidationException(new ConstraintViolationList([new ConstraintViolation('The sibling must be another attribute value of the same node.', null, [], $data, 'sibling', $data->sibling)]));
        }

        return PositionPlacement::BEFORE === $data->position ? PositionPlacement::before($sibling) : PositionPlacement::after($sibling);
    }

    /**
     * An attribute value of the node by id, never one of another node.
     */
    private function find(Node $node, mixed $id): ?AttributeValue
    {
        $attributeValue = $node->getAttributeValues()->findFirst(
            fn (int $key, mixed $attributeValue) => $attributeValue instanceof AttributeValue && null !== $id && (string) $attributeValue->getId() === (string) $id,
        );

        return $attributeValue instanceof AttributeValue ? $attributeValue : null;
    }

    /**
     * A JSON value as the attribute type stores it, null when it does not fit.
     */
    private static function typed(int $type, mixed $value): bool|\DateTimeInterface|float|int|string|null
    {
        return match ($type) {
            AttributeInterface::INTEGER_T => \is_int($value) ? $value : null,
            // Numeric strings too: Core reads percents back as strings.
            AttributeInterface::DECIMAL_T, AttributeInterface::PERCENT_T => \is_int($value) || \is_float($value) ? $value : (\is_string($value) && is_numeric($value) ? (float) $value : null),
            AttributeInterface::BOOLEAN_T => \is_bool($value) ? $value : null,
            AttributeInterface::DATE_T, AttributeInterface::DATETIME_T => \is_string($value) && '' !== trim($value) ? self::date($value) : null,
            default => \is_string($value) ? $value : null,
        };
    }

    private static function date(string $value): ?\DateTimeImmutable
    {
        try {
            // Stored without offset, read back in the server timezone: convert to it.
            return (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        } catch (\Exception) {
            return null;
        }
    }
}
