<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Document;

use RZ\Roadiz\ApiBundle\Repository\AdminFolderRepository;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\FolderVoter;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Folder ids of a write body: a folder the user may read (FolderVoter::READ, as `/api/admin/folders/{id}`), else a
 * 404.
 */
final readonly class AdminFolderReferences
{
    public function __construct(
        private AdminFolderRepository $folderRepository,
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    /**
     * @throws NotFoundHttpException when the folder does not exist or is not readable
     */
    public function get(int $id): Folder
    {
        $folder = $this->folderRepository->find($id);
        if (null === $folder || !$this->authorizationChecker->isGranted(FolderVoter::READ, $folder)) {
            throw new NotFoundHttpException(\sprintf('Folder %d not found.', $id));
        }

        return $folder;
    }
}
