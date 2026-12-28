<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Search;

use RZ\Roadiz\ApiBundle\Admin\Resource\AdminFolder;
use RZ\Roadiz\ApiBundle\Repository\AdminFolderRepository;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\FolderTranslation;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `folders` search group: folders listed by `/api/admin/folders?search=` (folder names and
 * translated names; ROLE_ACCESS_DOCUMENTS, as FolderVoter::READ), as `{id, folderName, name}`,
 * most recently updated first.
 *
 * @internal
 */
final readonly class FoldersSearchContributor implements AdminSearchContributorInterface
{
    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
        private AdminFolderRepository $folderRepository,
    ) {
    }

    #[\Override]
    public function getKey(): string
    {
        return 'folders';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Folders';
    }

    #[\Override]
    public function search(AdminSearchQuery $query, int $offset, int $limit): array
    {
        if (!$this->authorizationChecker->isGranted('ROLE_ACCESS_DOCUMENTS')) {
            return [[], 0];
        }

        [$folders, $total] = $this->folderRepository->search($query->search, $offset, $limit);

        return [array_map(fn (Folder $folder) => [
            'id' => $folder->getId(),
            'folderName' => $folder->getFolderName(),
            'name' => AdminFolder::nameOf($folder),
            'nameLocale' => AdminFolder::nameLocaleOf($folder),
            'matchLocale' => $query->matchLocale($folder->getTranslatedFolders(), fn (FolderTranslation $translation) => [$translation->getName()]),
        ], $folders), $total];
    }
}
