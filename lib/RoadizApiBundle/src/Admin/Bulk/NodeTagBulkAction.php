<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Bulk;

use RZ\Roadiz\ApiBundle\Admin\Node\AdminTagReferences;
use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Node\NodeTagger;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\TagVoter;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Links tags to the nodes of the `Node` listing (`tag`, after their own tags) or unlinks them (`untag`), through
 * NodeTagger, as the back-office bulk tag actions. `parameters.tags` lists tag ids: an unreadable tag is a 404
 * (AdminTagReferences), a tag the actor may not link (TagVoter::ATTACH) a 403. Each node needs NodeVoter::EDIT_TAGS;
 * nodes whose tags would not change are granted but left unchanged.
 *
 * @experimental the contract may still change
 *
 * @internal
 */
final readonly class NodeTagBulkAction implements AdminBulkActionInterface
{
    public function __construct(
        private NodeTagger $nodeTagger,
        private AdminTagReferences $tagReferences,
        private ActorAuthorizationChecker $authorizationChecker,
        private AdminNodeRepository $nodeRepository,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return Node::class;
    }

    #[\Override]
    public static function getOperation(): ?string
    {
        return null;
    }

    #[\Override]
    public static function getNames(): array
    {
        return ['tag', 'untag'];
    }

    #[\Override]
    public function resolveParameters(Actor $actor, string $name, array $parameters): array
    {
        $ids = $parameters['tags'] ?? null;
        if (!\is_array($ids) || [] === $ids || !array_is_list($ids)) {
            throw new UnprocessableEntityHttpException('"parameters.tags" must be a non-empty list of tag ids.');
        }
        $tags = [];
        foreach ($ids as $id) {
            $tag = $this->tagReferences->get(AdminQueryFilters::itemId($id) ?? throw new UnprocessableEntityHttpException('"parameters.tags" must be a non-empty list of tag ids.'));
            if ('tag' === $name) {
                // Voted before any node, as the folder actions do.
                $this->authorizationChecker->denyAccessUnlessGranted($actor, TagVoter::ATTACH, $tag);
            }
            $tags[] = $tag;
        }

        return ['tag' => 'tag' === $name, 'tags' => $tags];
    }

    #[\Override]
    public function findReadable(Actor $actor, array $ids): array
    {
        return array_values(array_filter(
            $this->nodeRepository->findByIds($ids),
            fn (Node $node) => $this->authorizationChecker->isGranted($actor, NodeVoter::READ, $node),
        ));
    }

    #[\Override]
    public function isGranted(Actor $actor, object $item, array $parameters): bool
    {
        \assert($item instanceof Node);
        try {
            $this->nodeTagger->checkMany($actor, [$item], ...self::changes($parameters));
        } catch (AccessDeniedException) {
            return false;
        }

        return true;
    }

    #[\Override]
    public function check(Actor $actor, array $items, array $parameters): CheckResult
    {
        return $this->nodeTagger->checkMany($actor, self::nodes($items), ...self::changes($parameters));
    }

    #[\Override]
    public function apply(Actor $actor, array $items, array $parameters): void
    {
        $this->nodeTagger->applyMany($actor, self::nodes($items), ...self::changes($parameters));
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return array{list<Tag>, list<Tag>} tags to link and tags to unlink
     */
    private static function changes(array $parameters): array
    {
        $tags = $parameters['tags'] ?? null;
        \assert(\is_array($tags) && array_is_list($tags));
        $tags = array_map(fn (mixed $tag) => $tag instanceof Tag ? $tag : throw new \LogicException('Not a tag.'), $tags);

        return true === ($parameters['tag'] ?? null) ? [$tags, []] : [[], $tags];
    }

    /**
     * @param list<object> $items
     *
     * @return list<Node>
     */
    private static function nodes(array $items): array
    {
        return array_map(fn (object $item) => $item instanceof Node ? $item : throw new \LogicException('Not a node.'), $items);
    }
}
