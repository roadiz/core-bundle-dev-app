<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\NodeSource;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesDeletedEvent;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesPreUpdatedEvent;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesUpdatedEvent;
use RZ\Roadiz\CoreBundle\Explorer\ExplorerProviderInterface;
use RZ\Roadiz\CoreBundle\Explorer\ExplorerProviderLocator;
use RZ\Roadiz\CoreBundle\Explorer\RoleAwareExplorerProviderInterface;
use RZ\Roadiz\CoreBundle\Model\LeafMoveInput;
use RZ\Roadiz\CoreBundle\Node\NodeFieldRelationWriter;
use RZ\Roadiz\CoreBundle\NodeSource\Exception\InvalidFieldValueException;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodesSourcesRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\CustomFormVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\DocumentVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeTypeFieldVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\UserVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Updates the fields of a node-source on behalf of an actor, from a merge-patch NodesSourcesInput.
 *
 * The actor must be granted EDIT_CONTENT on the node-source and NodeTypeFieldVoter::VIEW on each edited
 * node-type field sent, changed or not (voted before its value is read). Only values that change are voted
 * further and written: EDIT_BASE_CONTENT to change a base field (title, publication dates, SEO fields), and on
 * newly referenced items: READ on unpublished nodes, DocumentVoter::ATTACH and READ on documents,
 * CustomFormVoter::READ on custom forms, UserVoter::VIEW on users, READ on other many-to-many and many-to-one
 * entities when a voter supports them, the role of a role-aware explorer provider; a refused reference is the
 * same violation as an unknown one. Values are checked by
 * NodeSourceFieldRules: `required` on the final state of the fields the actor may view (or of the fields sent
 * only, see NodesSourcesInput::$requiredOnSentFieldsOnly), the other rules on
 * changed values. A shared block cannot be placed inside itself. Hidden and children-nodes fields sent are ignored with a warning; a universal field changed where
 * universal fields are not edited (see NodeSourceEditableFields) is a violation.
 *
 * Changes are saved in one transaction: NodesSourcesPreUpdatedEvent is dispatched before the flush and
 * NodesSourcesUpdatedEvent after it, both inside the transaction; external effects are sent after the commit.
 * checkDelete() and delete() delete one translation of a node.
 */
final readonly class NodesSourcesUpdater
{
    /** How base fields are denormalized. */
    private const array BASE_TYPES = [
        'title' => FieldType::STRING_T,
        'publishedAt' => FieldType::DATETIME_T,
        'unpublishedAt' => FieldType::DATETIME_T,
        'metaTitle' => FieldType::STRING_T,
        'metaDescription' => FieldType::TEXT_T,
        'noIndex' => FieldType::BOOLEAN_T,
    ];

    public function __construct(
        private DecoratedNodeTypes $nodeTypes,
        private NodeSourceEditableFields $editableFields,
        private NodeSourceFieldDenormalizer $denormalizer,
        private NodeSourceFieldRules $rules,
        private NodeFieldRelationWriter $relationWriter,
        private ExplorerProviderLocator $explorerProviderLocator,
        private ManagerRegistry $managerRegistry,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        private EventDispatcherInterface $eventDispatcher,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        private AllStatusesNodesSourcesRepository $allStatusesNodesSourcesRepository,
    ) {
    }

    /**
     * @throws AccessDeniedException when the actor may not make one of the changes
     */
    public function check(Actor $actor, NodesSources $source, NodesSourcesInput $input): CheckResult
    {
        return $this->plan($actor, $source, $input)[0];
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not make one of the changes
     * @throws ValidationFailedException when a value is invalid
     */
    public function update(Actor $actor, NodesSources $source, NodesSourcesInput $input): NodesSources
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        [$result, $writes] = $this->plan($actor, $source, $input);
        $result->throwIfInvalid($input);
        if ([] === $writes) {
            return $source;
        }

        return $this->transactionRunner->run(function () use ($actor, $source, $writes): NodesSources {
            foreach ($writes as $name => [$field, $value]) {
                $this->write($source, $name, $field, $value);
            }
            $this->eventDispatcher->dispatch(new NodesSourcesPreUpdatedEvent($source));
            $this->managerRegistry->getManagerForClass(NodesSources::class)?->flush();
            $this->eventDispatcher->dispatch(new NodesSourcesUpdatedEvent($source));
            if (isset($writes[self::sharedBlockField($this->nodeTypes->get($source->getNodeTypeName())) ?? ''])) {
                // Another shared block is shown in every translation of the placement.
                foreach ($source->getNode()->getNodeSources() as $otherSource) {
                    if ($otherSource !== $source) {
                        $this->eventDispatcher->dispatch(new NodesSourcesUpdatedEvent($otherSource));
                    }
                }
            }

            $this->logger->info($this->translator->trans('node_source.%node_source%.updated.%translation%', [
                '%node_source%' => $source->getNode()->getNodeName(),
                '%translation%' => $source->getTranslation()->getName(),
            ]), $actor->logContext($source));

            return $source;
        });
    }

    /**
     * Checks the removal of a node-source (one translation of its node): the actor must be granted
     * NodeVoter::DELETE on it, and the last node-source of a node cannot be removed (a violation).
     *
     * @throws AccessDeniedException when the actor may not remove the node-source
     */
    public function checkDelete(Actor $actor, NodesSources $source): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::DELETE, $source);
        $violations = $this->removalViolations($source, $this->allStatusesNodesSourcesRepository->countByNode($source->getNode()));

        return new CheckResult($violations, [
            sprintf('nodes/%s/sources/%s', $source->getNode()->getId(), $source->getTranslation()->getLocale()) => [
                'from' => $source->getId(),
                'to' => null,
            ],
        ]);
    }

    /**
     * Removes a node-source in one transaction. Its node is locked and its node-sources counted again inside
     * the transaction, so that concurrent removals cannot remove every translation of a node.
     * NodesSourcesDeletedEvent is dispatched before the removal is flushed, while the node-source still has its
     * id; external effects are sent after the commit.
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not remove the node-source
     * @throws ValidationFailedException when it is the last node-source of its node
     */
    public function delete(Actor $actor, NodesSources $source): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->checkDelete($actor, $source)->throwIfInvalid($source);

        $this->transactionRunner->run(function () use ($actor, $source): void {
            $node = $source->getNode();
            $manager = $this->managerRegistry->getManagerForClass(NodesSources::class);
            if (!$manager instanceof EntityManagerInterface) {
                throw new \LogicException('No entity manager for node-sources.');
            }
            // Serializes the removals of the node translations; the locking count reads the latest committed
            // rows, even in a transaction whose snapshot was taken earlier.
            $manager->lock($node, LockMode::PESSIMISTIC_WRITE);
            $violations = $this->removalViolations($source, $this->allStatusesNodesSourcesRepository->countByNode($node, forUpdate: true));
            if ($violations->count() > 0) {
                throw new ValidationFailedException($source, $violations);
            }

            $translationName = $source->getTranslation()->getName();
            $this->eventDispatcher->dispatch(new NodesSourcesDeletedEvent($source));
            $node->removeNodeSources($source);
            $manager->remove($source);
            $manager->flush();

            $this->logger->info($this->translator->trans('node_source.%node_source%.deleted.%translation%', [
                '%node_source%' => $node->getNodeName(),
                '%translation%' => $translationName,
            ]), $actor->logContext($node));
        });
    }

    /**
     * The last node-source of a node cannot be removed.
     */
    private function removalViolations(NodesSources $source, int $sourceCount): ConstraintViolationList
    {
        $violations = new ConstraintViolationList();
        if ($sourceCount <= 1) {
            $parameters = [
                '%node_source%' => $source->getNode()->getNodeName(),
                '%translation%' => $source->getTranslation()->getName(),
            ];
            $violations->add(new ConstraintViolation(
                $this->translator->trans('node_source.%node_source%.%translation%.cant.deleted', $parameters),
                'node_source.%node_source%.%translation%.cant.deleted',
                $parameters,
                $source,
                '',
                $source->getTranslation()->getLocale(),
            ));
        }

        return $violations;
    }

    /**
     * @return array{CheckResult, array<string, array{NodeTypeField|null, mixed}>} the check result and the values
     *                                                                             to write, by field name
     */
    private function plan(Actor $actor, NodesSources $source, NodesSourcesInput $input): array
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::EDIT_CONTENT, $source);
        $nodeType = $this->nodeTypes->get($source->getNodeTypeName())
            ?? throw new \LogicException(sprintf('Node type "%s" does not exist.', $source->getNodeTypeName()));
        $withUniversal = $this->editableFields->needsUniversalFields($source);
        $prefix = sprintf('nodes/%s/sources/%s/', $source->getNode()->getId(), $source->getTranslation()->getLocale());
        $violations = new ConstraintViolationList();
        $changes = [];
        $warnings = [];
        $writes = [];

        foreach ($input->values as $name => $value) {
            $name = (string) $name;
            $field = $nodeType->getFieldByName($name);
            if (null === $field && !\array_key_exists($name, self::BASE_TYPES)) {
                $violations->add($this->violation($input, $name, $value, 'This field was not expected.'));
                continue;
            }
            $descriptor = $field ?? (new NodeTypeField())->setName($name)->setType(self::BASE_TYPES[$name]);
            // Decided before reading any value, so that the answer discloses nothing about the stored one.
            if (null !== $field) {
                if (!$this->isEdited($field, true)) {
                    $warnings[] = $this->translator->trans('node_source.field.%field%.is.not.edited.and.ignored', ['%field%' => $name]);
                    continue;
                }
                $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeTypeFieldVoter::VIEW, $field);
            }
            try {
                $new = $this->denormalizer->denormalize($descriptor, $value);
            } catch (InvalidFieldValueException $exception) {
                $violations->add($this->violation($input, $name, $value, $exception->messageTemplate, $exception->parameters));
                continue;
            }
            if (null === $field) {
                // Saved as their setters do: the meta fields are not nullable, text is trimmed.
                $new = match ($name) {
                    'title' => \is_string($new) ? trim($new) : $new,
                    'metaTitle', 'metaDescription' => trim((string) $new),
                    default => $new,
                };
            }
            $current = null !== $field ? $this->denormalizer->current($source, $field) : $source->{self::baseGetter($name)}();
            $from = $this->denormalizer->normalize($descriptor, $current);
            $to = $this->denormalizer->normalize($descriptor, $new);
            if ($from === $to) {
                continue;
            }

            if (null === $field) {
                if (('publishedAt' === $name && !$nodeType->isPublishable()) || ('unpublishedAt' === $name && !$nodeType->isUnpublishable())) {
                    $violations->add($this->violation($input, $name, $value, 'This field was not expected.'));
                    continue;
                }
                $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::EDIT_BASE_CONTENT, $source);
                $violations->addAll($this->rules->validateBase($name, $new));
            } elseif (!$this->isEdited($field, $withUniversal)) {
                $violations->add($this->violation($input, $name, $value, 'This field was not expected.'));
                continue;
            } else {
                try {
                    $this->denyUnlessCanReference($actor, $field, $current, $new);
                } catch (AccessDeniedException) {
                    // Same violation as an unknown reference: whether an item exists is not disclosed.
                    $violations->add($this->violation($input, $name, $value, 'This value is not valid.'));
                    continue;
                }
                if ($name === self::sharedBlockField($nodeType) && \is_array($new) && $this->placesInsideItself($source->getNode(), $new, $current)) {
                    $violations->add($this->violation($input, $name, $value, 'A shared block cannot be placed inside itself.'));
                    continue;
                }
                if (\in_array($field->getType(), [FieldType::NODES_T, FieldType::CUSTOM_FORMS_T], true) && $source->getNode()->getNodeSources()->count() > 1) {
                    $warnings[] = $this->translator->trans('node_source.field.%field%.is.shared.by.all.translations', ['%field%' => $name]);
                }
                // Existing references are kept valid: only added ones must match the field rules on node-types.
                $violations->addAll($this->rules->validate($field, $new, true, \is_array($current) ? $current : null));
            }

            $changes[$prefix.$name] = ['from' => $from, 'to' => $to];
            $writes[$name] = [$field, $new];
        }

        // When a publication date changes, unpublishedAt must be later than publishedAt. Node types without
        // publishedAt are not checked.
        if ((isset($writes['publishedAt']) || isset($writes['unpublishedAt'])) && $nodeType->isPublishable() && $nodeType->isUnpublishable()) {
            $publishedAt = isset($writes['publishedAt']) ? $writes['publishedAt'][1] : $source->getPublishedAt();
            $unpublishedAt = isset($writes['unpublishedAt']) ? $writes['unpublishedAt'][1] : $source->getUnpublishedAt();
            if ($publishedAt instanceof \DateTimeInterface && $unpublishedAt instanceof \DateTimeInterface && $unpublishedAt <= $publishedAt) {
                $violations->add($this->violation($input, 'unpublishedAt', $input->values['unpublishedAt'] ?? null, 'unpublished_at.must_be_after.published_at'));
            }
        }

        // `required` on the final state of the unchanged fields the actor may view.
        foreach ($this->editableFields->fields($source, $nodeType) as $field) {
            if ($input->requiredOnSentFieldsOnly && !\array_key_exists($field->getName(), $input->values)) {
                continue;
            }
            if (!isset($writes[$field->getName()]) && $this->authorizationChecker->isGranted($actor, NodeTypeFieldVoter::VIEW, $field)) {
                $violations->addAll($this->rules->validate($field, $this->denormalizer->current($source, $field), false));
            }
        }

        return [new CheckResult($violations, $changes, $warnings), $writes];
    }

    /**
     * Name of the field referencing the shared block a node of this type places (NodeType::getSharedBlock()).
     */
    private static function sharedBlockField(?NodeType $nodeType): ?string
    {
        return $nodeType?->getSharedBlock()['field'] ?? null;
    }

    /**
     * Whether one of the newly referenced nodes is the placement itself or one of its ancestors.
     *
     * @param array<mixed> $new
     */
    private function placesInsideItself(Node $placement, array $new, mixed $current): bool
    {
        foreach ($new as $node) {
            if (
                $node instanceof Node
                && !(\is_array($current) && \in_array($node, $current, true))
                && (new LeafMoveInput($placement))->createsCycle($node)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the field is edited on a node-source: visible, with a value of its own, universal ones only
     * when $withUniversal.
     */
    private function isEdited(NodeTypeField $field, bool $withUniversal): bool
    {
        return $field->isVisible()
            && FieldType::CHILDREN_T !== $field->getType()
            && ($withUniversal || !$field->isUniversal());
    }

    /**
     * Votes on the items newly referenced by a changed relation field; items already referenced are kept.
     */
    private function denyUnlessCanReference(Actor $actor, NodeTypeField $field, mixed $current, mixed $new): void
    {
        $added = fn (): array => array_filter(
            \is_array($new) ? $new : [$new],
            fn (mixed $item) => \is_object($item) && !\in_array($item, \is_array($current) ? $current : [$current], true),
        );

        switch ($field->getType()) {
            case FieldType::NODES_T:
                foreach ($added() as $node) {
                    if ($node instanceof Node && !$node->isPublished()) {
                        $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::READ, $node);
                    }
                }
                break;
            case FieldType::DOCUMENTS_T:
                $currentDocuments = array_column(\is_array($current) ? $current : [], 'document');
                foreach (array_column(\is_array($new) ? $new : [], 'document') as $document) {
                    if (!\in_array($document, $currentDocuments, true)) {
                        $this->authorizationChecker->denyAccessUnlessGranted($actor, DocumentVoter::ATTACH, $document);
                        $this->authorizationChecker->denyAccessUnlessGranted($actor, DocumentVoter::READ, $document);
                    }
                }
                break;
            case FieldType::CUSTOM_FORMS_T:
                foreach ($added() as $customForm) {
                    $this->authorizationChecker->denyAccessUnlessGranted($actor, CustomFormVoter::READ, $customForm);
                }
                break;
            case FieldType::MANY_TO_MANY_T:
            case FieldType::MANY_TO_ONE_T:
                foreach ($added() as $entity) {
                    if ($entity instanceof User) {
                        $this->authorizationChecker->denyAccessUnlessGranted($actor, UserVoter::VIEW, $entity);
                    } else {
                        $this->authorizationChecker->denyAccessUnlessGrantedWhenVoted($actor, 'READ', $entity);
                    }
                }
                break;
            case FieldType::SINGLE_PROVIDER_T:
            case FieldType::MULTI_PROVIDER_T:
                $class = ExplorerProviderLocator::resolveClass((string) ($field->getDefaultValuesAsArray()['classname'] ?? ''));
                if (is_a($class, ExplorerProviderInterface::class, true)) {
                    $provider = $this->explorerProviderLocator->getProvider($class);
                    if ($provider instanceof RoleAwareExplorerProviderInterface) {
                        $this->authorizationChecker->denyAccessUnlessGranted($actor, $provider->getRequiredRole());
                    }
                }
                break;
        }
    }

    private function write(NodesSources $source, string $name, ?NodeTypeField $field, mixed $value): void
    {
        if (null === $field) {
            $source->{'set'.ucfirst($name)}($value);

            return;
        }

        /* @phpstan-ignore-next-line argument.type (denormalized for this field type) */
        match ($field->getType()) {
            FieldType::DOCUMENTS_T => $this->relationWriter->replaceDocuments($source, $field, $value),
            FieldType::NODES_T => $this->relationWriter->replaceNodes($source->getNode(), $field, $value),
            FieldType::CUSTOM_FORMS_T => $this->relationWriter->replaceCustomForms($source->getNode(), $field, $value),
            default => $source->{$field->getSetterName()}($value),
        };
    }

    private static function baseGetter(string $name): string
    {
        return ('noIndex' === $name ? 'is' : 'get').ucfirst($name);
    }

    /**
     * @param array<string, string> $parameters
     */
    private function violation(NodesSourcesInput $input, string $name, mixed $value, string $template, array $parameters = []): ConstraintViolation
    {
        return new ConstraintViolation(
            $this->translator->trans($template, $parameters, 'validators'),
            $template,
            $parameters,
            $input,
            $name,
            $value,
        );
    }
}
