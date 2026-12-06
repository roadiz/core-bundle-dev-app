<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Node;

use RZ\Roadiz\CoreBundle\Entity\Node;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Node settings to save: start from fromNode() and change the fields to update.
 * Mutable, so that a form can be bound to it.
 */
final class NodeSettingsInput
{
    /**
     * Fields voted with NodeVoter::EDIT_STATUS, the others with EDIT_SETTING, and home with EDIT_HOME.
     */
    public const array STATUS_FIELDS = ['visible', 'hideChildren', 'locked', 'shadow'];

    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 255)]
        public string $nodeName = '',
        public bool $dynamicNodeName = true,
        public bool $home = false,
        public bool $visible = true,
        public bool $hideChildren = false,
        public bool $locked = false,
        public bool $shadow = false,
        #[Assert\Choice(callback: [self::class, 'childrenOrderChoices'])]
        public string $childrenOrder = 'position',
        #[Assert\Choice(choices: ['ASC', 'DESC'])]
        public string $childrenOrderDirection = 'ASC',
        #[Assert\NotNull]
        #[Assert\GreaterThanOrEqual(value: 0)]
        public ?int $ttl = 0,
    ) {
    }

    public static function fromNode(Node $node): self
    {
        return new self(
            nodeName: $node->getNodeName(),
            dynamicNodeName: $node->isDynamicNodeName(),
            home: $node->isHome(),
            visible: $node->isVisible(),
            hideChildren: $node->isHidingChildren(),
            locked: $node->isLocked(),
            shadow: $node->isShadow(),
            childrenOrder: $node->getChildrenOrder(),
            childrenOrderDirection: $node->getChildrenOrderDirection(),
            ttl: $node->getTtl(),
        );
    }

    /**
     * @return list<string>
     */
    public static function childrenOrderChoices(): array
    {
        return array_values(Node::$orderingFields);
    }
}
