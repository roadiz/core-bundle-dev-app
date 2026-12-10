<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Listing;

use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\ApiBundle\Admin\Document\AdminDocumentNormalizer;
use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\ApiBundle\Repository\AdminDocumentRepository;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Repository\FolderRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\FolderVoter;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Documents the actor may read, private ones included, raw copies excluded, filtered in the
 * query (AdminDocumentRepository) so that totals only count readable documents. An unreadable
 * `folder` is a 404. Served by `GET /api/admin/documents`.
 *
 * @experimental the contract may still change
 */
final readonly class DocumentListing implements AdminListingInterface
{
    public function __construct(
        private ActorAuthorizationChecker $authorizationChecker,
        private AdminDocumentRepository $documentRepository,
        private FolderRepository $folderRepository,
        private AdminDocumentNormalizer $normalizer,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return Document::class;
    }

    #[\Override]
    public static function getOperation(): ?string
    {
        return null;
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Documents';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Documents the user may read, private ones included, sorted by id.';
    }

    #[\Override]
    public function getFilters(): array
    {
        return [
            new AdminListingFilter('search', 'string', 'File names, embed ids, translated names, descriptions and copyrights.'),
            new AdminListingFilter('private', 'boolean', 'Private documents.'),
            new AdminListingFilter('mimeType', 'string', 'A family (`image`, `video`…) or an exact type (`image/png`).'),
            new AdminListingFilter('embedPlatform', 'string', 'Embed platform, e.g. `youtube`.'),
            new AdminListingFilter('folder', 'id', 'Folder id, its sub-folders included (404 when not readable).'),
            new AdminListingFilter('exists', 'map', '`exists[folder]`: documents filed in at least one folder (`true`) or in none (`false`).', values: ['folder']),
            new AdminListingFilter('orphan', 'boolean', 'Documents used nowhere, thumbnails excluded.'),
            new AdminListingFilter('duplicate', 'boolean', 'Documents sharing their file with another readable document.'),
            new AdminListingFilter('order', 'map', 'Sort, `asc` or `desc` (then by id).', values: AdminDocumentRepository::ORDER_FIELDS),
        ];
    }

    #[\Override]
    public function isGranted(Actor $actor): bool
    {
        return $this->authorizationChecker->isGranted($actor, 'ROLE_ACCESS_DOCUMENTS');
    }

    #[\Override]
    public function count(Actor $actor, array $filters): int
    {
        return AdminListingQuery::count($this->createQueryBuilder($actor, $filters));
    }

    #[\Override]
    public function page(Actor $actor, array $filters, int $offset, int $limit): array
    {
        return AdminListingQuery::page($this->createQueryBuilder($actor, $filters), $offset, $limit);
    }

    #[\Override]
    public function row(object|array $item): array
    {
        \assert($item instanceof Document);

        return ['id' => (int) $item->getId(), 'label' => $this->normalizer->label($item)];
    }

    /**
     * @param array<string, mixed> $query
     */
    private function createQueryBuilder(Actor $actor, array $query): QueryBuilder
    {
        $filters = [];
        foreach (['search', 'mimeType', 'embedPlatform'] as $name) {
            if (null !== $value = AdminQueryFilters::string($query, $name)) {
                $filters[$name] = $value;
            }
        }
        foreach (['private', 'orphan', 'duplicate'] as $name) {
            if (null !== $value = AdminQueryFilters::boolean($query, $name)) {
                $filters[$name] = $value;
            }
        }
        // exists[folder]: filed in at least one folder, or in none.
        if (null !== $value = AdminQueryFilters::boolean(AdminQueryFilters::map($query, 'exists'), 'folder')) {
            $filters['hasFolder'] = $value;
        }
        if (null !== $folderId = AdminQueryFilters::string($query, 'folder')) {
            $folder = $this->folderRepository->find(AdminQueryFilters::id($folderId));
            if (null === $folder || !$this->authorizationChecker->isGranted($actor, FolderVoter::READ, $folder)) {
                throw new NotFoundHttpException('Folder not found.');
            }
            // Documents of its sub-folders too, as in the back-office.
            $filters['folders'] = [(int) $folder->getId(), ...array_map(intval(...), $this->folderRepository->findAllChildrenIdFromFolder($folder))];
        }

        return $this->documentRepository->createAdminListQueryBuilder(
            // CustomFormAnswerVoter::READ of Core only needs this role, for every answer.
            $this->authorizationChecker->isGranted($actor, 'ROLE_ACCESS_CUSTOMFORMS'),
            $filters,
            AdminQueryFilters::order($query, AdminDocumentRepository::ORDER_FIELDS, 'Documents'),
        );
    }
}
