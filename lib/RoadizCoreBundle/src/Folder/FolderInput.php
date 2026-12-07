<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Folder;

use RZ\Roadiz\CoreBundle\Entity\Folder;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Editable settings of a folder. Its name is stored as a slug, which must be unique.
 */
final class FolderInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 250)]
        public string $folderName = '',
        public bool $visible = true,
        public bool $locked = false,
        #[Assert\Length(max: 7)]
        public ?string $color = '#000000',
    ) {
    }

    public static function fromFolder(Folder $folder): self
    {
        return new self($folder->getFolderName(), $folder->isVisible(), $folder->isLocked(), $folder->getColor());
    }
}
