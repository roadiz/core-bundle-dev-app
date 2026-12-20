<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tag;

use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Form\Constraint\HexadecimalColor;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Editable settings of a tag. Its name is stored as a slug, which must be unique.
 */
final class TagInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 250)]
        public string $tagName = '',
        public bool $visible = true,
        public bool $locked = false,
        #[HexadecimalColor]
        public ?string $color = '#000000',
        #[Assert\Choice(choices: ['position', 'tagName', 'createdAt', 'updatedAt'])]
        public string $childrenOrder = 'position',
        #[Assert\Choice(choices: ['ASC', 'DESC'])]
        public string $childrenOrderDirection = 'ASC',
    ) {
    }

    public static function fromTag(Tag $tag): self
    {
        return new self(
            $tag->getTagName(),
            $tag->isVisible(),
            $tag->isLocked(),
            $tag->getColor(),
            $tag->getChildrenOrder(),
            $tag->getChildrenOrderDirection(),
        );
    }
}
