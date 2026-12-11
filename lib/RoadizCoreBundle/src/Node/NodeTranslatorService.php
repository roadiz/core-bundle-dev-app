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
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodesSourcesRepository;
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
 * Translates a node, and its descendants with the offspring option, on behalf of an actor granted
 * NodeVoter::TRANSLATE on each translated node.
 *
 * Each new node-source is a copy of the node-source in the requested base translation, else of the default
 * translation one, else of the first one: check() warns about this fallback. A node already translated is a
 * violation, unless descendants are translated too: then existing node-sources are skipped, so that an
 * interrupted translation can be resumed. Changes are saved in one transaction; NodesSourcesCreatedEvent then
 * NodesSourcesUpdatedEvent are dispatched for each new node-source after the flush.
 */
final readonly class NodeTranslatorService
{
    public function __construct(
        private NodeTranslator $nodeTranslator,
        private AllStatusesNodesSourcesRepository $allStatusesNodesSourcesRepository,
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
        $nodes = $this->nodes($node, $input->offspring);
        foreach ($nodes as $translated) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::TRANSLATE, $translated);
        }

        $violations = new ConstraintViolationList();
        $changes = [];
        $warnings = [];
        $to = $input->to->getLocale();
        if (!$input->offspring && $this->isTranslated($node, $input)) {
            $violations->add(new ConstraintViolation($this->translator->trans('The node already has a node-source in this translation.', [], 'validators'), 'The node already has a node-source in this translation.', [], $node, 'translation', $to));
        }
        foreach ($this->untranslated($nodes, $input) as $translated) {
            $baseSource = $this->nodeTranslator->findBaseSource($translated, $input->from);
            if (null === $baseSource) {
                $violations->add(new ConstraintViolation($this->translator->trans('The node has no node-source to translate from.', [], 'validators'), 'The node has no node-source to translate from.', [], $translated, 'sourceTranslation', null));
                continue;
            }
            $from = $baseSource->getTranslation()->getLocale();
            $changes[sprintf('nodes/%s/sources/%s', $translated->getId(), $to)] = ['from' => null, 'to' => $from];
            if (null !== $input->from && $input->from->getLocale() !== $from) {
                $warnings[] = $this->translator->trans('node.%name%.translated.from.%locale%.instead.of.%from%', [
                    '%name%' => $translated->getNodeName(),
                    '%locale%' => $from,
                    '%from%' => $input->from->getLocale(),
                ]);
            }
        }

        return new CheckResult($violations, $changes, $warnings);
    }

    /**
     * @param (\Closure(NodesSources): void)|null $prepare called with each new node-source before the flush, to fill
     *                                                     it (a translate assistant)
     *
     * @return list<NodesSources> the new node-sources
     *
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not translate one of the nodes
     * @throws ValidationFailedException when the node is already translated (without offspring) or has no node-source
     */
    public function translate(Actor $actor, Node $node, NodeTranslationInput $input, ?\Closure $prepare = null): array
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->check($actor, $node, $input)->throwIfInvalid($node);

        return $this->transactionRunner->run(function () use ($actor, $node, $input, $prepare): array {
            $created = [];
            foreach ($this->untranslated($this->nodes($node, $input->offspring), $input) as $translated) {
                $baseSource = $this->nodeTranslator->findBaseSource($translated, $input->from)
                    ?? throw new \LogicException('Checked node has a node-source.');
                $created[] = $this->nodeTranslator->createSource($baseSource, $input->to);
            }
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

            if ([] !== $created) {
                $context = ['entity' => $created[0]];
                if ($actor->isSystem()) {
                    $context['username'] = 'system';
                }
                $this->logger->info($this->translator->trans('node.%name%.translated', ['%name%' => $node->getNodeName()]), $context);
            }

            return $created;
        });
    }

    /**
     * @return list<Node> the node then, with offspring, its descendants, parents first
     */
    private function nodes(Node $node, bool $offspring): array
    {
        $nodes = [$node];
        if ($offspring) {
            /** @var Node $child */
            foreach ($node->getChildren() as $child) {
                $nodes = [...$nodes, ...$this->nodes($child, true)];
            }
        }

        return $nodes;
    }

    /**
     * @param list<Node> $nodes
     *
     * @return list<Node>
     */
    private function untranslated(array $nodes, NodeTranslationInput $input): array
    {
        return array_values(array_filter($nodes, fn (Node $node) => !$this->isTranslated($node, $input)));
    }

    private function isTranslated(Node $node, NodeTranslationInput $input): bool
    {
        return null !== $this->allStatusesNodesSourcesRepository->findOneByNodeAndTranslation($node, $input->to);
    }
}
