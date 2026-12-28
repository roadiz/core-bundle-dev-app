<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminFolderDocumentCounts;
use RZ\Roadiz\ApiBundle\Repository\AdminDocumentRepository;
use RZ\Roadiz\ApiBundle\Repository\AdminFolderRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\FolderVoter;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/folders/document_counts?id[]=…`: number of documents of at most MAX_IDS folders, counted in one query
 * with the visibility rules of `/api/admin/documents`. Unknown, malformed and unreadable ids are left out, as in
 * `/usage_counts`.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminFolderDocumentCounts>
 *
 * @internal
 */
final readonly class FolderDocumentCountsProvider implements AdminFilteredCollectionProviderInterface
{
    public const int MAX_IDS = 100;

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private AdminFolderRepository $folderRepository,
        private AdminDocumentRepository $documentRepository,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): AdminFolderDocumentCounts
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $user = $this->adminAuthentication->getUser();

        $ids = AdminQueryFilters::strings($context['filters'] ?? [], 'id') ?? throw new BadRequestHttpException('"id" must list at least one id, e.g. id[]=1&id[]=2.');
        $ids = array_values(array_unique($ids));
        if (\count($ids) > self::MAX_IDS) {
            throw new BadRequestHttpException(\sprintf('"id" lists at most %d ids.', self::MAX_IDS));
        }

        $folderIds = [];
        foreach ($this->folderRepository->findBy(['id' => array_map(intval(...), array_filter($ids, ctype_digit(...)))], ['id' => 'ASC']) as $folder) {
            if ($this->authorizationChecker->isGranted(FolderVoter::READ, $folder)) {
                $folderIds[] = (int) $folder->getId();
            }
        }
        $counts = $this->documentRepository->countByFolder(
            // Same rule as DocumentListing: attachments of custom form answers need this role.
            $this->authorizationChecker->isGranted('ROLE_ACCESS_CUSTOMFORMS'),
            $folderIds,
        );

        /** @var \ArrayObject<string, array{direct: int, subtree: int}> $items */
        $items = new \ArrayObject();
        foreach ($folderIds as $id) {
            $items[(string) $id] = $counts[$id] ?? ['direct' => 0, 'subtree' => 0];
        }

        return new AdminFolderDocumentCounts($user, $items);
    }
}
