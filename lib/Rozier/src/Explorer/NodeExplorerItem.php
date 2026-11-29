<?php

declare(strict_types=1);

namespace Themes\Rozier\Explorer;

use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodesSourcesDocuments;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Explorer\AbstractExplorerItem;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\Documents\Models\DocumentInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class NodeExplorerItem extends AbstractExplorerItem
{
    public function __construct(
        private readonly Node $node,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly Security $security,
        private readonly DecoratedNodeTypes $nodeTypesBag,
        private readonly ?string $locale = null,
    ) {
    }

    public function getId(): string|int
    {
        return $this->node->getId();
    }

    private function getNodeSource(Node $node): ?NodesSources
    {
        if (null !== $this->locale) {
            $nodeSource = $node->getNodeSources()->filter(
                fn (NodesSources $nodeSource) => $nodeSource->getTranslation()->getPreferredLocale() === $this->locale
            )->first() ?: null;
            if (null !== $nodeSource) {
                return $nodeSource;
            }
        }

        // If no locale is specified, return the default translation
        return $node->getNodeSources()->filter(
            fn (NodesSources $nodeSource) => $nodeSource->getTranslation()->isDefaultTranslation()
        )->first() ?: null;
    }

    public function getAlternativeDisplayable(): ?string
    {
        $parent = $this->node->getParent();

        if (!$parent instanceof Node) {
            return null;
        }

        $items = [];
        foreach ([$parent, $parent->getParent()] as $ancestor) {
            // Do not disclose unpublished ancestors the user cannot read (outside its chroot).
            if ($ancestor instanceof Node && ($ancestor->isPublished() || $this->security->isGranted(NodeVoter::READ, $ancestor))) {
                $items[] = $this->getNodeSource($ancestor)?->getTitle() ?? $ancestor->getNodeName();
            }
        }

        return implode(' / ', array_reverse($items));
    }

    public function getDisplayable(): string
    {
        return $this->getNodeSource($this->node)?->getTitle() ?? $this->node->getNodeName();
    }

    public function getOriginal(): Node
    {
        return $this->node;
    }

    public function getEditItemPath(): ?string
    {
        /** @var NodesSources|null $nodeSource */
        $nodeSource = $this->getNodeSource($this->node);

        if (null === $nodeSource) {
            if ($this->security->isGranted(NodeVoter::EDIT_SETTING, $this->node)) {
                return $this->urlGenerator->generate('nodesEditPage', [
                    'nodeId' => $this->node->getId(),
                ]);
            }

            return null;
        }

        /** @var Translation $translation */
        $translation = $nodeSource->getTranslation();

        if ($this->security->isGranted(NodeVoter::EDIT_CONTENT, $nodeSource)) {
            return $this->urlGenerator->generate('nodesEditSourcePage', [
                'nodeId' => $this->node->getId(),
                'translationId' => $translation->getId(),
            ]);
        }

        return null;
    }

    public function getThumbnail(): ?DocumentInterface
    {
        /** @var NodesSources|null $nodeSource */
        $nodeSource = $this->getNodeSource($this->node);

        /** @var NodesSourcesDocuments|null $thumbnail */
        $thumbnail = $nodeSource?->getDocumentsByFields()->first() ?: null;

        return $thumbnail?->getDocument() ?? null;
    }

    public function isPublished(): bool
    {
        return $this->node->isPublished();
    }

    public function getColor(): string
    {
        return $this->nodeTypesBag->get($this->node->getNodeTypeName())->getColor() ?? '#000000';
    }
}
