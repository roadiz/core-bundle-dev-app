<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Node;

use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Event\Node\NodeTaggedEvent;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\TagVoter;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Changes the tags of nodes on behalf of an actor.
 *
 * The actor must be granted NodeVoter::EDIT_TAGS on each node, and TagVoter::ATTACH on each tag it links
 * (a tag already linked to the node is not voted again); unlinking a tag needs no tag vote. Changes are saved
 * in one transaction; NodeTaggedEvent is dispatched after the flush, inside the transaction, once for each node
 * whose tags changed.
 */
final readonly class NodeTagger
{
    public function __construct(
        private ManagerRegistry $managerRegistry,
        private ActorAuthorizationChecker $authorizationChecker,
        private TransactionRunner $transactionRunner,
        private EventDispatcherInterface $eventDispatcher,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<Tag> $tags the new tags of the node, in order
     *
     * @throws AccessDeniedException when the actor may not change the node tags or link one of the new tags
     */
    public function check(Actor $actor, Node $node, array $tags): CheckResult
    {
        return new CheckResult(changes: $this->plan($actor, [$node], fn () => self::unique($tags))[0]);
    }

    /**
     * Replaces the tags of a node; their order is kept.
     *
     * @param list<Tag> $tags
     *
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not change the node tags or link one of the new tags
     */
    public function setTags(Actor $actor, Node $node, array $tags): Node
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $tags = self::unique($tags);
        [, $changed] = $this->plan($actor, [$node], fn () => $tags);
        if ([] !== $changed) {
            $this->save($actor, $changed, fn () => $node->setTags($tags));
        }

        return $node;
    }

    /**
     * Checks linking tags to several nodes and unlinking others; each node and each linked tag is voted.
     *
     * @param list<Node> $nodes
     * @param list<Tag>  $add
     * @param list<Tag>  $remove
     *
     * @throws AccessDeniedException when the actor may not change the tags of one of the nodes or link one of the tags
     */
    public function checkMany(Actor $actor, array $nodes, array $add, array $remove = []): CheckResult
    {
        return new CheckResult(changes: $this->plan($actor, $nodes, self::bulk($add, $remove))[0]);
    }

    /**
     * Links tags to several nodes (after their own tags) and unlinks others.
     *
     * @param list<Node> $nodes
     * @param list<Tag>  $add
     * @param list<Tag>  $remove
     *
     * @return int how many nodes changed
     *
     * @throws ReadOnlyActorException when the actor is read-only
     * @throws AccessDeniedException  when the actor may not change the tags of one of the nodes or link one of the tags
     */
    public function applyMany(Actor $actor, array $nodes, array $add, array $remove = []): int
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $next = self::bulk($add, $remove);
        [, $changed] = $this->plan($actor, $nodes, $next);
        if ([] !== $changed) {
            $this->save($actor, $changed, function () use ($changed, $next): void {
                foreach ($changed as $node) {
                    $node->setTags($next($node));
                }
            });
        }

        return \count($changed);
    }

    /**
     * Votes, then computes the new tags of each node.
     *
     * @param list<Node>                $nodes
     * @param \Closure(Node): list<Tag> $next  the new tags of a node
     *
     * @return array{array<string, array{from: list<int|string|null>, to: list<int|string|null>}>, list<Node>}
     */
    private function plan(Actor $actor, array $nodes, \Closure $next): array
    {
        $changes = [];
        $changed = [];
        $attachable = [];
        foreach ($nodes as $node) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, NodeVoter::EDIT_TAGS, $node);
            $current = $node->getTags()->getValues();
            $tags = $next($node);
            $currentKeys = array_map(self::key(...), $current);
            foreach ($tags as $tag) {
                if (!\in_array(self::key($tag), $currentKeys, true)) {
                    $attachable[self::key($tag)] = $tag;
                }
            }
            $from = array_map(fn (Tag $tag) => $tag->getId(), $current);
            $to = array_map(fn (Tag $tag) => $tag->getId(), $tags);
            if ($from !== $to) {
                $changes[sprintf('nodes/%s/tags', $node->getId())] = ['from' => $from, 'to' => $to];
                $changed[] = $node;
            }
        }
        foreach ($attachable as $tag) {
            $this->authorizationChecker->denyAccessUnlessGranted($actor, TagVoter::ATTACH, $tag);
        }

        return [$changes, $changed];
    }

    /**
     * @param list<Node> $nodes the changed nodes
     */
    private function save(Actor $actor, array $nodes, \Closure $change): void
    {
        $this->transactionRunner->run(function () use ($actor, $nodes, $change): void {
            $change();
            $this->managerRegistry->getManagerForClass(Node::class)?->flush();

            foreach ($nodes as $node) {
                $this->eventDispatcher->dispatch(new NodeTaggedEvent($node));

                $context = ['entity' => $node->getNodeSources()->first() ?: $node];
                if ($actor->isSystem()) {
                    $context['username'] = 'system';
                }
                $this->logger->info($this->translator->trans('node.%node%.tags.updated', ['%node%' => $node->getNodeName()]), $context);
            }
        });
    }

    /**
     * @param list<Tag> $add
     * @param list<Tag> $remove
     *
     * @return \Closure(Node): list<Tag>
     */
    private static function bulk(array $add, array $remove): \Closure
    {
        $removed = array_map(self::key(...), $remove);

        return fn (Node $node): array => array_values(array_filter(
            self::unique([...$node->getTags()->getValues(), ...$add]),
            fn (Tag $tag) => !\in_array(self::key($tag), $removed, true),
        ));
    }

    /**
     * @param list<Tag> $tags
     *
     * @return list<Tag> the tags, each once, in order
     */
    private static function unique(array $tags): array
    {
        $unique = [];
        foreach ($tags as $tag) {
            $unique[self::key($tag)] ??= $tag;
        }

        return array_values($unique);
    }

    private static function key(Tag $tag): string
    {
        return null !== $tag->getId() ? 'id:'.$tag->getId() : 'object:'.spl_object_id($tag);
    }
}
