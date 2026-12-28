<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Explorer;

use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Setting;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\Uid\Uuid;

/**
 * Id and label of any entity. Back-office links, thumbnails and colors belong to the items of RoadizRozierBundle.
 */
final class EntityExplorerItem extends AbstractExplorerItem
{
    /**
     * @param array{displayable?: string} $configuration `displayable`: method returning the label of a project entity
     */
    public function __construct(
        private readonly PersistableInterface $entity,
        private readonly array $configuration = [],
    ) {
    }

    #[\Override]
    public function getId(): string|int|Uuid
    {
        $entity = $this->entity instanceof NodesSources ? $this->entity->getNode() : $this->entity;

        return $entity->getId() ?? throw new \RuntimeException('Entity must have an ID');
    }

    #[\Override]
    public function getAlternativeDisplayable(): ?string
    {
        return null;
    }

    #[\Override]
    public function getDisplayable(): string
    {
        $label = match (true) {
            $this->entity instanceof CustomForm => $this->entity->getDisplayName(),
            $this->entity instanceof NodesSources => $this->entity->getTitle() ?? $this->entity->getNode()->getNodeName(),
            $this->entity instanceof Node => $this->nodeLabel($this->entity),
            $this->entity instanceof Tag => ($this->entity->getTranslatedTags()->first() ?: null)?->getName() ?? $this->entity->getTagName(),
            $this->entity instanceof Folder => ($this->entity->getTranslatedFolders()->first() ?: null)?->getName() ?? $this->entity->getName(),
            $this->entity instanceof Document => ($this->entity->getDocumentTranslations()->first() ?: null)?->getName() ?: (string) $this->entity,
            $this->entity instanceof Setting => $this->entity->getName(),
            $this->entity instanceof User => trim($this->entity->getFirstName().' '.$this->entity->getLastName()) ?: $this->entity->getUsername(),
            default => $this->configuredLabel(),
        };

        return $label ?? (string) $this->getId();
    }

    #[\Override]
    public function getOriginal(): PersistableInterface
    {
        return $this->entity;
    }

    private function nodeLabel(Node $node): string
    {
        $source = $node->getNodeSources()->findFirst(
            static fn (int $key, NodesSources $source): bool => $source->getTranslation()->isDefaultTranslation()
        );

        return $source?->getTitle() ?? $node->getNodeName();
    }

    private function configuredLabel(): ?string
    {
        $label = [$this->entity, $this->configuration['displayable'] ?? ''];
        $label = \is_callable($label) ? $label() : $this->entity;

        return match (true) {
            $label instanceof \DateTimeInterface => $label->format('c'),
            \is_scalar($label), $label instanceof \Stringable => (string) $label,
            default => null,
        };
    }
}
