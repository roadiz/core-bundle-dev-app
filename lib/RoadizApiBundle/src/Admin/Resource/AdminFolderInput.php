<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\Folder;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of `POST /api/admin/folders` and `POST /api/admin/folders/{id}/children` (FolderManager::create).
 *
 * @internal
 */
final class AdminFolderInput
{
    public function __construct(
        /** Folder name, stored as a unique slug; its label in the default translation. */
        #[Assert\NotBlank]
        #[Assert\Length(max: 250)]
        public string $folderName = '',
        public bool $visible = true,
        public bool $locked = false,
        #[Assert\Length(max: 7)]
        public ?string $color = '#000000',
    ) {
    }

    /**
     * The folder to create, not persisted: the subject of the CREATE vote of a root folder.
     */
    #[Ignore]
    public function getEntity(): Folder
    {
        return (new Folder())->setFolderName($this->folderName);
    }
}
