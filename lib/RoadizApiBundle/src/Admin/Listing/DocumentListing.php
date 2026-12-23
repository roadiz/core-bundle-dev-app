<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Listing;

use Doctrine\ORM\QueryBuilder;
use RZ\Roadiz\ApiBundle\Admin\Document\AdminDocumentNormalizer;
use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\ApiBundle\Repository\AdminDocumentRepository;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Repository\FolderRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\FolderVoter;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Documents the actor may read, private ones included, raw copies excluded, filtered in the
 * query (AdminDocumentRepository) so that totals only count readable documents. An unreadable
 * `folder` is a 404. Served by `GET /api/admin/documents`.
 *
 * `exists[alt|description|copyright]` test the translated name (alternative text), description and
 * copyright, blank values counting as missing, in `locale` when given (a missing translation then
 * counts as missing), else in any translation. An unknown locale is a 400.
 *
 * @experimental the contract may still change
 *
 * @internal
 */
final readonly class DocumentListing extends AbstractQueryBuilderListing implements AdminFacetedListingInterface
{
    use QueryBuilderFacetsTrait;

    public function __construct(
        private ActorAuthorizationChecker $authorizationChecker,
        private AdminDocumentRepository $documentRepository,
        private FolderRepository $folderRepository,
        private TranslationRepository $translationRepository,
        private AdminDocumentNormalizer $normalizer,
    ) {
    }

    #[\Override]
    public static function getResourceClass(): string
    {
        return Document::class;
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
            new AdminListingFilter('locale', 'locale', 'Language of `exists[alt|description|copyright]` (any language by default), see /api/admin/translations.'),
            new AdminListingFilter('exists', 'map', '`exists[folder]`: documents filed in at least one folder (`true`) or in none (`false`); `exists[alt|description|copyright]`: documents with a non-blank translated name (alternative text), description or copyright (in `locale` when given), or without.', values: ['folder', 'alt', 'description', 'copyright']),
            new AdminListingFilter('orphan', 'boolean', 'Documents used nowhere, thumbnails excluded.'),
            new AdminListingFilter('duplicate', 'boolean', 'Documents sharing their file with another readable document.'),
            new AdminListingFilter('createdAt', 'dateRange', 'Creation date (bounds included).'),
            new AdminListingFilter('order', 'map', 'Sort, `asc` or `desc` (then by id).', values: AdminDocumentRepository::ORDER_FIELDS),
        ];
    }

    #[\Override]
    public function isGranted(Actor $actor): bool
    {
        return $this->authorizationChecker->isGranted($actor, 'ROLE_ACCESS_DOCUMENTS');
    }

    #[\Override]
    public function row(object|array $item): array
    {
        \assert($item instanceof Document);

        return ['id' => (int) $item->getId(), 'label' => $this->normalizer->label($item), 'labelLocale' => $this->normalizer->labelLocale($item)];
    }

    private function facetItem(): string
    {
        return 'd.id';
    }

    private function facetExpressions(): array
    {
        return [
            'private' => ['value' => 'd.private', 'cast' => boolval(...)],
            'mimeType' => ['value' => 'd.mimeType', 'cast' => strval(...)],
            'embedPlatform' => ['value' => "NULLIF(d.embedPlatform, '')", 'cast' => strval(...)],
        ];
    }

    #[\Override]
    protected function createQueryBuilder(Actor $actor, array $query): QueryBuilder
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
        $exists = AdminQueryFilters::map($query, 'exists');
        foreach (['folder' => 'hasFolder', 'alt' => 'hasAlt', 'description' => 'hasDescription', 'copyright' => 'hasCopyright'] as $key => $name) {
            if (null !== $value = AdminQueryFilters::boolean($exists, $key)) {
                $filters[$name] = $value;
            }
        }
        if (null !== $translationId = AdminQueryFilters::translationId($query, 'locale', $this->translationRepository)) {
            $filters['translation'] = $translationId;
        }
        foreach (AdminQueryFilters::dateRange($query, 'createdAt') as $bound => $date) {
            $filters['created'.ucfirst($bound)] = $date;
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
