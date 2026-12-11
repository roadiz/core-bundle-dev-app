<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Node;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Entity\AttributeValue;
use RZ\Roadiz\CoreBundle\Entity\AttributeValueTranslation;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesUpdatedEvent;
use RZ\Roadiz\CoreBundle\Model\AttributeInterface;
use RZ\Roadiz\CoreBundle\Model\PositionPlacement;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodesSourcesRepository;
use RZ\Roadiz\CoreBundle\Repository\AttributeValueRepository;
use RZ\Roadiz\CoreBundle\Repository\AttributeValueTranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Adds, changes, resets, removes and moves the attribute values of a node on behalf of an actor, who must be granted
 * NodeVoter::EDIT_ATTRIBUTE on the node.
 *
 * Values are checked by attribute type: at most 254 characters (dates excepted), a valid email, one of the options
 * of an enum attribute in the value translation. A node whose type is not attributable gets no attribute, and a
 * value is only moved relatively to another value of the same node. Changes are saved in one transaction; only
 * editing a value dispatches NodesSourcesUpdatedEvent, after the flush, inside the transaction.
 */
final readonly class NodeAttributeManager
{
    public function __construct(
        private ValidatorInterface $validator,
        private ManagerRegistry $managerRegistry,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        private EventDispatcherInterface $eventDispatcher,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        private NodeTypes $nodeTypesBag,
        private AllStatusesNodesSourcesRepository $allStatusesNodesSourcesRepository,
        private AttributeValueTranslationRepository $attributeValueTranslationRepository,
        private AttributeValueRepository $attributeValueRepository,
    ) {
    }

    /**
     * @throws AccessDeniedException when the actor may not edit the node attributes
     */
    public function checkAdd(Actor $actor, Node $node, Attribute $attribute): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::EDIT_ATTRIBUTE, $node);
        $violations = new ConstraintViolationList();
        $nodeType = $this->nodeTypesBag->get($node->getNodeTypeName());
        if (!$nodeType instanceof NodeType || !$nodeType->isAttributable()) {
            $violations->add($this->violation($node, 'This node type does not accept attributes.', 'attribute', $attribute->getCode()));
        }

        return new CheckResult($violations, [
            sprintf('nodes/%s/attribute_values/new/attribute', $node->getId()) => ['from' => null, 'to' => $attribute->getCode()],
        ]);
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not edit the node attributes
     * @throws ValidationFailedException when the node type is not attributable
     */
    public function add(Actor $actor, Node $node, Attribute $attribute): AttributeValue
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkAdd($actor, $node, $attribute)->throwIfInvalid($attribute);

        return $this->transactionRunner->run(function () use ($actor, $node, $attribute): AttributeValue {
            $attributeValue = (new AttributeValue())->setAttribute($attribute);
            $attributeValue->setAttributable($node);
            $manager = $this->manager();
            // Positioned after the other values of the node on persist.
            $manager->persist($attributeValue);
            $node->addAttributeValue($attributeValue);
            $manager->flush();
            $this->log($actor, 'attribute.%name%.added_to_node.%nodeName%', $attributeValue, null);

            return $attributeValue;
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not edit the node attributes
     */
    public function checkValue(Actor $actor, AttributeValue $attributeValue, Translation $translation, AttributeValueInput $input): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::EDIT_ATTRIBUTE, $attributeValue->getAttributable());
        $violations = $this->validateValue($attributeValue, $translation, $input->value);

        $changes = [];
        $from = self::stored($this->findTranslation($attributeValue, $translation)?->getValue());
        $to = self::stored($input->value);
        if ($from !== $to) {
            $changes[sprintf('attribute_values/%s/translations/%s/value', $attributeValue->getId(), $translation->getLocale())] = [
                'from' => $from,
                'to' => $to,
            ];
        }
        if ($attributeValue->getRealm()?->getId() !== $input->realm?->getId()) {
            $changes[sprintf('attribute_values/%s/realm', $attributeValue->getId())] = [
                'from' => $attributeValue->getRealm()?->getId(),
                'to' => $input->realm?->getId(),
            ];
        }

        return new CheckResult($violations, $changes);
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not edit the node attributes
     * @throws ValidationFailedException when the value does not fit the attribute type
     */
    public function setValue(Actor $actor, AttributeValue $attributeValue, Translation $translation, AttributeValueInput $input): AttributeValue
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $result = $this->checkValue($actor, $attributeValue, $translation, $input);
        $result->throwIfInvalid($input);
        if ([] === $result->changes) {
            return $attributeValue;
        }

        return $this->transactionRunner->run(function () use ($actor, $attributeValue, $translation, $input): AttributeValue {
            $manager = $this->manager();
            if (null !== $attributeValue->getId()) {
                // A concurrent request (double submit) waits here, then finds the translation this one creates.
                $this->attributeValueRepository->lockForUpdate($attributeValue);
            }
            $attributeValueTranslation = $this->findTranslation($attributeValue, $translation);
            if (null === $attributeValueTranslation) {
                $attributeValueTranslation = (new AttributeValueTranslation())
                    ->setAttributeValue($attributeValue)
                    ->setTranslation($translation);
                $attributeValue->getAttributeValueTranslations()->add($attributeValueTranslation);
                $manager->persist($attributeValueTranslation);
            }
            $attributeValueTranslation->setValue($input->value);
            $attributeValue->setRealm($input->realm);
            $manager->flush();

            $source = $this->allStatusesNodesSourcesRepository->findOneByNodeAndTranslation($attributeValue->getAttributable(), $translation);
            if (null !== $source) {
                $this->eventDispatcher->dispatch(new NodesSourcesUpdatedEvent($source));
            }
            $this->log($actor, 'attribute_value_translation.%name%.updated_from_node.%nodeName%', $attributeValue, $translation);

            return $attributeValue;
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not edit the node attributes
     */
    public function checkReset(Actor $actor, AttributeValue $attributeValue, Translation $translation): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::EDIT_ATTRIBUTE, $attributeValue->getAttributable());
        $attributeValueTranslation = $this->findTranslation($attributeValue, $translation);
        if (null === $attributeValueTranslation) {
            return new CheckResult();
        }

        return new CheckResult(changes: [
            sprintf('attribute_values/%s/translations/%s/value', $attributeValue->getId(), $translation->getLocale()) => [
                'from' => self::stored($attributeValueTranslation->getValue()),
                'to' => null,
            ],
        ]);
    }

    /**
     * Removes the value of one translation: the attribute value and its other translations stay.
     *
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not edit the node attributes
     */
    public function reset(Actor $actor, AttributeValue $attributeValue, Translation $translation): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkReset($actor, $attributeValue, $translation);
        $attributeValueTranslation = $this->findTranslation($attributeValue, $translation);
        if (null === $attributeValueTranslation) {
            return;
        }

        $this->transactionRunner->run(function () use ($actor, $attributeValue, $attributeValueTranslation, $translation): void {
            $attributeValue->getAttributeValueTranslations()->removeElement($attributeValueTranslation);
            $manager = $this->manager();
            $manager->remove($attributeValueTranslation);
            $manager->flush();
            $this->log($actor, 'attribute.%name%.reset_for_node.%nodeName%', $attributeValue, $translation);
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not edit the node attributes
     */
    public function checkRemoval(Actor $actor, AttributeValue $attributeValue): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::EDIT_ATTRIBUTE, $attributeValue->getAttributable());

        return new CheckResult(changes: [
            sprintf('attribute_values/%s/attribute', $attributeValue->getId()) => [
                'from' => $attributeValue->getAttribute()?->getCode(),
                'to' => null,
            ],
        ]);
    }

    /**
     * Removes the attribute value from its node, with all its translations.
     *
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not edit the node attributes
     */
    public function remove(Actor $actor, AttributeValue $attributeValue): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkRemoval($actor, $attributeValue);

        $this->transactionRunner->run(function () use ($actor, $attributeValue): void {
            $this->log($actor, 'attribute.%name%.deleted_from_node.%nodeName%', $attributeValue, null);
            $attributeValue->getAttributable()->removeAttributeValue($attributeValue);
            $manager = $this->manager();
            $manager->remove($attributeValue);
            $manager->flush();
        });
    }

    /**
     * @throws AccessDeniedException when the actor may not edit the node attributes
     */
    public function checkMove(Actor $actor, AttributeValue $attributeValue, PositionPlacement $placement): CheckResult
    {
        $node = $attributeValue->getAttributable();
        $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::EDIT_ATTRIBUTE, $node);
        $violations = new ConstraintViolationList();
        $reference = $placement->reference;
        if (
            \in_array($placement->position, [PositionPlacement::BEFORE, PositionPlacement::AFTER], true)
            && (!$reference instanceof AttributeValue || $reference === $attributeValue || $reference->getAttributable()->getId() !== $node->getId())
        ) {
            $violations->add($this->violation(
                $attributeValue,
                'The reference must be another attribute value of the same node.',
                'position',
                $reference?->getId()
            ));
        }

        return new CheckResult($violations, [
            sprintf('attribute_values/%s/position', $attributeValue->getId()) => [
                'from' => $attributeValue->getPosition(),
                'to' => $placement->resolvePosition(),
            ],
        ]);
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not edit the node attributes
     * @throws ValidationFailedException when the reference is not another value of the same node
     */
    public function move(Actor $actor, AttributeValue $attributeValue, PositionPlacement $placement): AttributeValue
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkMove($actor, $attributeValue, $placement)->throwIfInvalid($placement);

        return $this->transactionRunner->run(function () use ($actor, $attributeValue, $placement): AttributeValue {
            // Positions of the node values are renumbered on flush.
            $attributeValue->setPosition($placement->resolvePosition());
            $this->manager()->flush();
            $this->log($actor, 'attribute.%name%.moved_in_node.%nodeName%', $attributeValue, null);

            return $attributeValue;
        });
    }

    private function validateValue(AttributeValue $attributeValue, Translation $translation, mixed $value): ConstraintViolationListInterface
    {
        $type = $attributeValue->getType();
        $stored = self::stored($value);
        $constraints = [];
        if (!\in_array($type, [AttributeInterface::DATE_T, AttributeInterface::DATETIME_T], true)) {
            $constraints[] = new Length(max: 254);
        }
        if (AttributeInterface::EMAIL_T === $type) {
            $constraints[] = new Email();
        }
        if (AttributeInterface::ENUM_T === $type) {
            $constraints[] = new Choice(choices: $attributeValue->getAttribute()?->getOptions($translation) ?? []);
        }

        return $this->validator->startContext()->atPath('value')->validate($stored, $constraints)->getViolations();
    }

    /**
     * The value as stored by AttributeValueTranslation::setValue().
     */
    private static function stored(mixed $value): ?string
    {
        return match (true) {
            null === $value => null,
            $value instanceof \DateTimeInterface => $value->format('Y-m-d H:i:s'),
            \is_scalar($value) => (string) $value,
            default => throw new \InvalidArgumentException('An attribute value must be a scalar or a date.'),
        };
    }

    private function findTranslation(AttributeValue $attributeValue, Translation $translation): ?AttributeValueTranslation
    {
        if (null === $attributeValue->getId()) {
            return null;
        }

        return $this->attributeValueTranslationRepository->findOneByValueAndTranslation($attributeValue, $translation);
    }

    private function log(Actor $actor, string $message, AttributeValue $attributeValue, ?Translation $translation): void
    {
        $node = $attributeValue->getAttributable();
        $source = null !== $translation
            ? $this->allStatusesNodesSourcesRepository->findOneByNodeAndTranslation($node, $translation)
            : null;
        $source ??= $node->getNodeSources()->first() ?: null;
        $context = ['entity' => $source ?? $node];
        if ($actor->isSystem()) {
            $context['username'] = 'system';
        }
        $this->logger->info($this->translator->trans($message, [
            '%name%' => $attributeValue->getAttribute()?->getLabelOrCode($translation),
            '%nodeName%' => $source?->getTitle() ?? $node->getNodeName(),
        ]), $context);
    }

    private function manager(): ObjectManager
    {
        return $this->managerRegistry->getManagerForClass(AttributeValue::class)
            ?? throw new \LogicException('No entity manager for attribute values.');
    }

    private function violation(Node|AttributeValue $root, string $message, string $path, mixed $invalidValue): ConstraintViolation
    {
        return new ConstraintViolation($this->translator->trans($message, [], 'validators'), $message, [], $root, $path, $invalidValue);
    }
}
