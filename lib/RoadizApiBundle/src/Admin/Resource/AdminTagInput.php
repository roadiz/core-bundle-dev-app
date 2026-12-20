<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Form\Constraint\HexadecimalColor;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of `POST /api/admin/tags` and `POST /api/admin/tags/{id}/children` (TagManager::create).
 */
final class AdminTagInput
{
    public function __construct(
        /** Tag name, stored as a unique slug; its name in the default translation. */
        #[Assert\NotBlank]
        #[Assert\Length(max: 250)]
        public string $tagName = '',
        public bool $visible = true,
        public bool $locked = false,
        #[HexadecimalColor]
        public ?string $color = '#000000',
        /** `position`, `tagName`, `createdAt` or `updatedAt`. */
        #[Assert\Choice(choices: ['position', 'tagName', 'createdAt', 'updatedAt'])]
        public string $childrenOrder = 'position',
        /** `ASC` or `DESC`. */
        #[Assert\Choice(choices: ['ASC', 'DESC'])]
        public string $childrenOrderDirection = 'ASC',
    ) {
    }

    /**
     * The tag to create, not persisted: the subject of the CREATE vote of a root tag.
     */
    #[Ignore]
    public function getEntity(): Tag
    {
        return (new Tag())->setTagName($this->tagName);
    }
}
