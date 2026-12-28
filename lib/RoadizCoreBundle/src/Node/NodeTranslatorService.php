<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Node;

use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesCreatedEvent;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesUpdatedEvent;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodeRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Translates nodes on behalf of an actor granted NodeVoter::TRANSLATE on each node reached: the given ones, their
 * descendants with the offspring option, or their blocks (PageBlockResolver) with the blocks option.
 *
 * Each new node-source is a copy of the node-source in the requested base translation, else of the default
 * translation one, else of the first one: the checks warn about this fallback. A single node already translated is a
 * violation, unless its descendants or blocks are translated too: then existing node-sources are skipped, so that an
 * interrupted translation can be resumed, or a partially translated page completed. Changes are saved in one
 * transaction; NodesSourcesCreatedEvent then NodesSourcesUpdatedEvent are dispatched for each new node-source after
 * the flush.
 */
final readonly class NodeTranslatorService
{
    /** Violation code: more node-sources to create than the maximum given to checkMany(). */
    public const string TOO_MANY = '5b0e6f0c-3c0e-4a52-9d53-9c1c1f7f2a86';

    public function __construct(
        private NodeTranslator $nodeTranslator,
        private AllStatusesNodeRepository $allStatusesNodeRepository,
        private PageBlockResolver $pageBlockResolver,
        private ManagerRegistry $managerRegistry,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        private EventDispatcherInterface $eventDispatcher,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Changes are `nodes/{id}/sources/{locale}`, from null to the locale of the copied node-source.
     *
     * @throws AccessDeniedException when the actor may not translate one of the nodes
     */
    public function check(Actor $actor, Node $node, NodeTranslationInput $input): CheckResult
    {
        return $this->planOne($actor, $node, $input)[0];
    }

    /**
     * @param (\Closure(NodesSources): void)|null $prepare called with each new node-source before the flush, to fill
     *                                                     it (a translate assistant)
     *
     * @return list<NodesSources> the new node-sources
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not translate one of the nodes
     * @throws ValidationFailedException when the node is already translated (without offspring nor blocks) or has no
     *                                   node-source
     */
    public function translate(Actor $actor, Node $node, NodeTranslationInput $input, ?\Closure $prepare = null): array
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        [$check, $baseSources] = $this->planOne($actor, $node, $input);
        $check->throwIfInvalid($node);

        return $this->save($actor, [$node], $baseSources, $input, $prepare);
    }

    /**
     * Checks translating several nodes: those already translated are skipped, a node reached several times (selected
     * with its parent) is translated once.
     *
     * @param list<Node> $nodes
     * @param int|null   $max   maximum number of node-sources to create: beyond, the only violation has the code
     *                          TOO_MANY and nothing else is checked
     *
     * @throws AccessDeniedException when the actor may not translate one of the nodes
     */
    public function checkMany(Actor $actor, array $nodes, NodeTranslationInput $input, ?int $max = null): CheckResult
    {
        return $this->plan($actor, $nodes, $input, $max)[0];
    }

    /**
     * Translates several nodes in one transaction, see checkMany().
     *
     * @param list<Node> $nodes
     *
     * @return list<NodesSources> the new node-sources
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not translate one of the nodes
     * @throws ValidationFailedException when one of the nodes has no node-source
     */
    public function translateMany(Actor $actor, array $nodes, NodeTranslationInput $input): array
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        [$check, $baseSources] = $this->plan($actor, $nodes, $input);
        $check->throwIfInvalid($nodes);

        return [] !== $baseSources ? $this->save($actor, $nodes, $baseSources, $input) : [];
    }

    /**
     * @return array{CheckResult, list<NodesSources>} the node-sources to copy
     */
    private function planOne(Actor $actor, Node $node, NodeTranslationInput $input): array
    {
        [$check, $baseSources] = $this->plan($actor, [$node], $input);
        if (!$input->offspring && !$input->blocks && [] === $baseSources && $check->isValid()) {
            $check->violations->add(new ConstraintViolation($this->translator->trans('The node already has a node-source in this translation.', [], 'validators'), 'The node already has a node-source in this translation.', [], $node, 'translation', $input->to->getLocale()));
        }

        return [$check, $baseSources];
    }

    /**
     * Votes, then finds the node-sources to copy.
     *
     * @param list<Node> $nodes
     *
     * @return array{CheckResult, list<NodesSources>}
     */
    private function plan(Actor $actor, array $nodes, NodeTranslationInput $input, ?int $max = null): array
    {
        $given = [];
        foreach ($nodes as $node) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::TRANSLATE, $node);
            $given[(int) $node->getId()] = $node;
        }
        $reached = $this->reachedIds(array_keys($given), $input);
        $missing = array_values(array_diff($reached, $this->allStatusesNodeRepository->findTranslatedIds($reached, (int) $input->to->getId())));
        // Counted before loading any node.
        if (null !== $max && \count($missing) > $max) {
            $parameters = ['%count%' => \count($missing), '%max%' => $max];

            return [new CheckResult(new ConstraintViolationList([
                new ConstraintViolation($this->translator->trans('Too many contents to translate at once: %count%, more than the maximum of %max%.', $parameters, 'validators'), 'Too many contents to translate at once: %count%, more than the maximum of %max%.', $parameters, null, '', null, code: self::TOO_MANY),
            ])), []];
        }

        foreach ($this->allStatusesNodeRepository->findByIds(array_values(array_diff($reached, array_keys($given), $missing))) as $translated) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::TRANSLATE, $translated);
        }
        $loaded = $given + $this->allStatusesNodeRepository->findByIdsWithSources($missing);
        $violations = new ConstraintViolationList();
        $changes = [];
        $warnings = [];
        $baseSources = [];
        $to = $input->to->getLocale();
        foreach ($missing as $id) {
            $node = $loaded[$id] ?? null;
            if (null === $node) {
                continue;
            }
            if (!isset($given[$id])) {
                $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::TRANSLATE, $node);
            }
            $baseSource = $this->nodeTranslator->findBaseSource($node, $input->from);
            if (null === $baseSource) {
                $violations->add(new ConstraintViolation($this->translator->trans('The node has no node-source to translate from.', [], 'validators'), 'The node has no node-source to translate from.', [], $node, 'sourceTranslation', null));
                continue;
            }
            $baseSources[] = $baseSource;
            $from = $baseSource->getTranslation()->getLocale();
            $changes[sprintf('nodes/%s/sources/%s', $id, $to)] = ['from' => null, 'to' => $from];
            if (null !== $input->from && $input->from->getLocale() !== $from) {
                $warnings[] = $this->translator->trans('node.%name%.translated.from.%locale%.instead.of.%from%', [
                    '%name%' => $node->getNodeName(),
                    '%locale%' => $from,
                    '%from%' => $input->from->getLocale(),
                ]);
            }
        }

        return [new CheckResult($violations, $changes, $warnings), $baseSources];
    }

    /**
     * @param list<Node>                          $nodes       the given nodes, each one logged when anything it
     *                                                         holds is translated
     * @param list<NodesSources>                  $baseSources
     * @param (\Closure(NodesSources): void)|null $prepare
     *
     * @return list<NodesSources>
     */
    private function save(Actor $actor, array $nodes, array $baseSources, NodeTranslationInput $input, ?\Closure $prepare = null): array
    {
        return $this->transactionRunner->run(function () use ($actor, $nodes, $baseSources, $input, $prepare): array {
            $created = array_map(fn (NodesSources $baseSource) => $this->nodeTranslator->createSource($baseSource, $input->to), $baseSources);
            if (null !== $prepare) {
                foreach ($created as $source) {
                    $prepare($source);
                }
            }
            $this->managerRegistry->getManagerForClass(NodesSources::class)?->flush();

            // Solr indexes on NodesSourcesUpdatedEvent only.
            foreach ($created as $source) {
                $this->eventDispatcher->dispatch(new NodesSourcesCreatedEvent($source));
                $this->eventDispatcher->dispatch(new NodesSourcesUpdatedEvent($source));
            }

            // One log by given node: a new node-source is that of the nearest given node holding it.
            $given = array_map(fn (Node $node) => $node->getId(), $nodes);
            $logged = [];
            foreach ($created as $source) {
                $node = $source->getNode();
                while (!\in_array($node->getId(), $given, true) && $node->getParent() instanceof Node) {
                    $node = $node->getParent();
                }
                if (!isset($logged[$node->getId()])) {
                    $logged[$node->getId()] = true;
                    $this->logger->info(
                        $this->translator->trans('node.%name%.translated', ['%name%' => $node->getNodeName()]),
                        $actor->logContext($node->getNodeSourcesByTranslation($input->to)->first() ?: $source),
                    );
                }
            }

            return $created;
        });
    }

    /**
     * @param list<int> $ids
     *
     * @return list<int> these nodes then their descendants, parents first, or their blocks; each one once
     */
    private function reachedIds(array $ids, NodeTranslationInput $input): array
    {
        if (!$input->offspring) {
            return $input->blocks
                ? array_values(array_unique([...$ids, ...$this->pageBlockResolver->findTranslatableBlockIds($ids, null !== $input->from ? (int) $input->from->getId() : null)]))
                : $ids;
        }
        $level = $ids;
        while ([] !== $level) {
            $children = array_column($this->allStatusesNodeRepository->findTreeLevel($level), 'id');
            sort($children);
            $level = array_values(array_diff($children, $ids));
            $ids = [...$ids, ...$level];
        }

        return $ids;
    }
}
