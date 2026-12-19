<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Node;

use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\Contracts\NodeType\NodeTypeClassLocatorInterface;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Entity\StackType;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\CoreBundle\Event\Node\NodeUpdatedEvent;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesDeletedEvent;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesUpdatedEvent;
use RZ\Roadiz\CoreBundle\NodeSource\NodeSourceFieldDenormalizer;
use RZ\Roadiz\CoreBundle\NodeSource\NodeSourceFieldRules;
use RZ\Roadiz\CoreBundle\Repository\NodeRepository;
use RZ\Roadiz\CoreBundle\Repository\NodesToNodesRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeTypeFieldVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Changes the node type of a node on behalf of an actor, who must be granted NodeVoter::TRANSTYPE on it.
 *
 * Its node-sources are replaced by node-sources of the new type, which keep the values of the fields of the same
 * name and type, the documents (position, hotspot and crop alignment included), URL aliases and redirections.
 * The same node type and a node type whose node-source class is not generated are violations. check() warns, per
 * translation, about each non-empty value that will be lost (only in fields the actor may view), about an
 * unpublication date the new type does not
 * manage, when the new type is not proposed or not allowed under the parent node (ChildTypePolicy), when node
 * reference fields of other nodes point to the node but do not accept the new type (only the nodes the actor may
 * read and the fields it may view), and when the `allowedChildren` of the new type exclude types of the current
 * children; nothing is written to check it.
 *
 * Changes are saved in one transaction: NodesSourcesDeletedEvent is dispatched for each old node-source before its
 * removal, NodeUpdatedEvent and NodesSourcesUpdatedEvent after the flush; external effects are sent after the
 * commit.
 */
final readonly class NodeTranstyperService
{
    /** Virtual field types whose values are kept by name: documents are copied, the others belong to the node. */
    private const array KEPT_VIRTUAL_TYPES = [FieldType::DOCUMENTS_T, FieldType::NODES_T, FieldType::CUSTOM_FORMS_T];

    public function __construct(
        private NodeTranstyper $nodeTranstyper,
        private DecoratedNodeTypes $nodeTypes,
        private ChildTypePolicy $childTypePolicy,
        private NodeTypeClassLocatorInterface $nodeTypeClassLocator,
        private NodeSourceFieldDenormalizer $denormalizer,
        private ManagerRegistry $managerRegistry,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        private EventDispatcherInterface $eventDispatcher,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        private NodeRepository $nodeRepository,
        private NodesToNodesRepository $nodesToNodesRepository,
    ) {
    }

    /**
     * @throws AccessDeniedException when the actor may not change the node type
     */
    public function check(Actor $actor, Node $node, NodeType $nodeType): CheckResult
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::TRANSTYPE, $node);
        $violations = new ConstraintViolationList();
        if ($node->getNodeTypeName() === $nodeType->getName()) {
            $violations->add($this->violation($node, 'The node already has this node type.', $nodeType));
        }
        $sourceClass = $this->nodeTypeClassLocator->getSourceEntityFullQualifiedClassName($nodeType);
        $manager = $this->managerRegistry->getManagerForClass(Node::class);
        if (!class_exists($sourceClass) || null === $manager || $manager->getMetadataFactory()->isTransient($sourceClass)) {
            $violations->add($this->violation($node, 'The node-source class of this node type does not exist.', $nodeType));
        }

        return new CheckResult($violations, [
            sprintf('nodes/%s/nodeType', $node->getId()) => ['from' => $node->getNodeTypeName(), 'to' => $nodeType->getName()],
        ], $this->warnings($actor, $node, $nodeType));
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not change the node type
     * @throws ValidationFailedException when the node type is the same or its node-source class does not exist
     */
    public function transtype(Actor $actor, Node $node, NodeType $nodeType): Node
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->check($actor, $node, $nodeType)->throwIfInvalid($nodeType);

        return $this->transactionRunner->run(function () use ($actor, $node, $nodeType): Node {
            // Before their removal, while they still have their id.
            foreach ($node->getNodeSources() as $source) {
                $this->eventDispatcher->dispatch(new NodesSourcesDeletedEvent($source));
            }
            $this->nodeTranstyper->transtype($node, $nodeType, false);
            $this->managerRegistry->getManagerForClass(Node::class)?->flush();

            $this->eventDispatcher->dispatch(new NodeUpdatedEvent($node));
            foreach ($node->getNodeSources() as $source) {
                $this->eventDispatcher->dispatch(new NodesSourcesUpdatedEvent($source));
            }

            $context = ['entity' => $node->getNodeSources()->first() ?: $node];
            if ($actor->isSystem()) {
                $context['username'] = 'system';
            }
            $this->logger->info($this->translator->trans('%node%.transtyped_to.%type%', [
                '%node%' => $node->getNodeName(),
                '%type%' => $nodeType->getName(),
            ]), $context);

            return $node;
        });
    }

    /**
     * @return list<string>
     */
    private function warnings(Actor $actor, Node $node, NodeType $nodeType): array
    {
        $warnings = [];
        $parent = $node->getParent();
        if (null !== $parent && !$this->childTypePolicy->isProposed($parent, $nodeType->getName())) {
            $warnings[] = $this->translator->trans('node_type.%type%.is.not.proposed.under.parent', ['%type%' => $nodeType->getName()]);
        }
        // A warning only: a transtyped node keeps its place.
        if (!$this->childTypePolicy->isAllowed($parent, $nodeType->getName())) {
            $warnings[] = $this->translator->trans('node_type.%type%.is.not.allowed.under.parent', ['%type%' => $nodeType->getName()]);
        }
        // Warnings only: existing references and children are kept. Referencing nodes the actor may not read, and
        // fields it may not view, are neither shown nor counted.
        $referrers = [];
        foreach ($this->nodesToNodesRepository->findReferencesToNode($node) as $reference) {
            $referrer = $reference->getNodeA();
            $referrers[$referrer->getNodeTypeName()][$reference->getFieldName()][(int) $referrer->getId()] = $referrer;
        }
        foreach ($referrers as $referrerType => $fields) {
            foreach ($fields as $fieldName => $nodes) {
                $field = $this->nodeTypes->get($referrerType)?->getFieldByName($fieldName);
                $accepted = null !== $field ? NodeSourceFieldRules::listDefaultValues($field) : [];
                if ([] === $accepted || \in_array($nodeType->getName(), $accepted, true)
                    || !$this->authorizationChecker->isGranted($actor, NodeTypeFieldVoter::VIEW, $field)) {
                    continue;
                }
                $count = \count(array_filter($nodes, fn (Node $referrer) => $this->authorizationChecker->isGranted($actor, NodeVoter::READ, $referrer)));
                if ($count > 0) {
                    $warnings[] = $this->translator->trans('node.referenced.by.%count%.%nodeType%.in.%field%.not.accepting.%type%', [
                        '%count%' => $count,
                        '%nodeType%' => $referrerType,
                        '%field%' => $fieldName,
                        '%type%' => $nodeType->getName(),
                    ]);
                }
            }
        }
        $excludedChildren = array_filter(
            $this->nodeRepository->findChildrenNodeTypeNames($node),
            fn (string $childType) => !$this->childTypePolicy->isAllowedByNodeType($nodeType->getName(), $childType)
                && !$node->getStackTypes()->exists(fn (int $key, StackType $stackType) => $stackType->getNodeTypeName() === $childType),
        );
        if ([] !== $excludedChildren) {
            $warnings[] = $this->translator->trans('node_type.%type%.does.not.allow.existing.children.%types%', [
                '%type%' => $nodeType->getName(),
                '%types%' => implode(', ', $excludedChildren),
            ]);
        }

        // Lost values of fields the actor may not view are only reported without their names.
        $lostFields = [];
        $hiddenLostFields = [];
        /** @var NodeTypeField $field */
        foreach ($this->nodeTypes->get($node->getNodeTypeName())?->getFields() ?? [] as $field) {
            $match = $nodeType->getFieldByName($field->getName());
            $kept = null !== $match && $match->getType() === $field->getType()
                && (!$field->isVirtual() || \in_array($field->getType(), self::KEPT_VIRTUAL_TYPES, true));
            if ($kept) {
                continue;
            }
            if ($this->authorizationChecker->isGranted($actor, NodeTypeFieldVoter::VIEW, $field)) {
                $lostFields[] = $field;
            } else {
                $hiddenLostFields[] = $field;
            }
        }
        /** @var NodesSources $source */
        foreach ($node->getNodeSources() as $source) {
            $locale = $source->getTranslation()->getLocale();
            foreach ($lostFields as $field) {
                $value = $this->denormalizer->normalize($field, $this->denormalizer->current($source, $field));
                if (!\in_array($value, [null, '', [], false], true)) {
                    $warnings[] = $this->translator->trans('node_source.field.%field%.in.%locale%.will.be.lost', [
                        '%field%' => $field->getName(),
                        '%locale%' => $locale,
                    ]);
                }
            }
            foreach ($hiddenLostFields as $field) {
                $value = $this->denormalizer->normalize($field, $this->denormalizer->current($source, $field));
                if (!\in_array($value, [null, '', [], false], true)) {
                    $warnings[] = $this->translator->trans('node_source.hidden_fields.in.%locale%.will.be.lost', ['%locale%' => $locale]);
                    break;
                }
            }
            if (null !== $source->getUnpublishedAt() && !$nodeType->isUnpublishable()) {
                $warnings[] = $this->translator->trans('node_source.unpublished_at.in.%locale%.will.be.lost', ['%locale%' => $locale]);
            }
        }

        return $warnings;
    }

    private function violation(Node $node, string $message, NodeType $nodeType): ConstraintViolation
    {
        return new ConstraintViolation($this->translator->trans($message, [], 'validators'), $message, [], $node, 'nodeType', $nodeType->getName());
    }
}
