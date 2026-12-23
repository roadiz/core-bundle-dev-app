<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Node;

use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Enum\NodeTranslationState;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodeRepository;

/**
 * Blocks of a page, and what they say of its translations.
 *
 * The blocks of a page are its descendants of a node-type which is not reachable, found without crossing a reachable
 * node: the blocks of a sub-page belong to the sub-page. Are left out, with what they hold:
 * - the children of a node hiding them (`hideChildren`): a list of items edited one by one, not the content of a page;
 * - the containers of shared blocks: a shared block belongs to no page. Its placement is a block of the page, the
 *   shared block it references is not.
 *
 * It answers for the whole site, without any access check: callers filter what they disclose.
 */
final readonly class PageBlockResolver
{
    public function __construct(
        private DecoratedNodeTypes $nodeTypes,
        private SharedBlockResolver $sharedBlockResolver,
        private AllStatusesNodeRepository $nodeRepository,
    ) {
    }

    /**
     * Blocks of a page (or nested in a block), whatever their status, deleted ones excluded.
     *
     * @return list<int> node ids, sorted
     */
    public function findBlockIds(int $nodeId): array
    {
        return $this->nodeRepository->findPageBlockIds($nodeId, $this->blockTypes());
    }

    /**
     * Blocks of several pages to translate from a language (null: the default one): those of findBlockIds() with a
     * node-source in this language or in the default one. A block without any of them was made for another language: it
     * is left out, with those nested in it.
     *
     * @param list<int> $nodeIds
     *
     * @return list<int> node ids, sorted
     */
    public function findTranslatableBlockIds(array $nodeIds, ?int $fromTranslationId): array
    {
        return $this->nodeRepository->findTranslatablePageBlockIds($nodeIds, $fromTranslationId, $this->blockTypes());
    }

    /**
     * State of the nodes in every translation of the site, in one query:
     * - `missing`: no node-source;
     * - `partial`: a node of a reachable node-type, one of whose blocks shown in the default translation has no
     *   node-source. Shown: published and visible, as the blocks it is nested in. So a block without node-source in the
     *   default translation, made for another language, is not a gap, nor are those nested in it;
     * - `complete` otherwise.
     *
     * @param list<int> $nodeIds
     *
     * @return array<int, array<string, NodeTranslationState>> state by locale (sorted) by node id
     */
    public function getTranslationStates(array $nodeIds): array
    {
        return $this->nodeRepository->findTranslationStates($nodeIds, $this->pageTypes(), $this->blockTypes());
    }

    /**
     * Every node `partial` in the translation, in one query.
     *
     * @return list<int> node ids
     */
    public function findPartiallyTranslatedIds(int $translationId): array
    {
        return $this->nodeRepository->findPartiallyTranslatedIds($translationId, $this->pageTypes(), $this->blockTypes());
    }

    /**
     * @return list<string>
     */
    private function pageTypes(): array
    {
        return array_values(array_map(fn (NodeType $nodeType) => $nodeType->getName(), $this->nodeTypes->allReachable()));
    }

    /**
     * @return list<string>
     */
    private function blockTypes(): array
    {
        return array_values(array_diff(
            array_map(fn (NodeType $nodeType) => $nodeType->getName(), $this->nodeTypes->allReachable(false)),
            $this->sharedBlockResolver->getContainerTypes(),
        ));
    }
}
