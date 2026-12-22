<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use RZ\Roadiz\ApiBundle\Admin\Document\AdminDocumentNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminFolder;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminFolderExport;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminTag;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminTagExport;
use RZ\Roadiz\ApiBundle\Repository\AdminDocumentRepository;
use RZ\Roadiz\ApiBundle\Repository\AdminFolderRepository;
use RZ\Roadiz\ApiBundle\Repository\AdminTagRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\FolderVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\TagVoter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/tags/{id}/export` and `GET /api/admin/folders/{id}/export?depth=&locale[]=`: a
 * tag or folder and its descendants down to `depth` (default 1, 0 for the item only), each as
 * its item, translations restricted to the requested locales (default: all; an unknown locale is
 * a 400). Null (404) unless TagVoter::READ or FolderVoter::READ is granted on the item; these
 * voters only need the role of the collection, so descendants are not filtered. Each folder
 * holds its readable documents as document items (see AdminDocumentNormalizer::canRead()),
 * custom form answer attachments filtered in the query as the document collection. An export
 * of more than `roadiz_api.admin.tree_max_nodes` items (documents included) is a 422, refused
 * before its items are loaded.
 *
 * @implements ProviderInterface<AdminTagExport|AdminFolderExport>
 *
 * @internal
 */
final readonly class LeafExportProvider implements ProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private AdminFolderRepository $folderRepository,
        private AdminTagRepository $tagRepository,
        private AdminDocumentRepository $documentRepository,
        private TranslationRepository $translationRepository,
        private AdminLeafTreeLoader $treeLoader,
        private AdminDocumentNormalizer $documentNormalizer,
        #[Autowire(param: 'roadiz_api.admin.tree_max_nodes')]
        private int $maxNodes,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): AdminTagExport|AdminFolderExport|null
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();
        $filters = $context['filters'] ?? [];
        $depth = AdminQueryFilters::integer($filters, 'depth', 1, 0, 999999);
        $locales = AdminQueryFilters::locales($filters, $this->translationRepository->getAllLocales());

        $id = AdminQueryFilters::itemId($uriVariables['id'] ?? null);
        $repository = AdminTagExport::class === $operation->getClass() ? $this->tagRepository : $this->folderRepository;
        $root = null !== $id ? $repository->find($id) : null;
        $readable = match (true) {
            $root instanceof Folder => $this->authorizationChecker->isGranted(FolderVoter::READ, $root),
            $root instanceof Tag => $this->authorizationChecker->isGranted(TagVoter::READ, $root),
            default => false,
        };
        if (!$readable || null === $root) {
            return null;
        }

        [$children] = $this->treeLoader->load([$root], $depth, null, 'lower "depth", or export its children one by one.');

        if ($root instanceof Tag) {
            // ponytail: the documents of each tag translation cost a query; batch them in
            // AdminTagRepository::findChildren() if large exports get slow.
            return $this->tag($root, $children, $locales);
        }

        $folderIds = [(int) $root->getId(), ...AdminLeafTreeLoader::ids(array_merge(...array_values($children)))];

        return $this->folder($root, $children, $this->documents($folderIds), $locales);
    }

    /**
     * Readable documents of the folders, by folder id, sorted by id.
     *
     * @param non-empty-list<int> $folderIds
     *
     * @return array<int, list<Document>>
     */
    private function documents(array $folderIds): array
    {
        // CustomFormAnswerVoter::READ of Core only needs this role, for every answer.
        $withAttachments = $this->authorizationChecker->isGranted('ROLE_ACCESS_CUSTOMFORMS');
        if (\count($folderIds) + $this->documentRepository->countInFolders($withAttachments, $folderIds) > $this->maxNodes) {
            throw new UnprocessableEntityHttpException(\sprintf('The export has more than %d items (folders and documents): lower "depth", or export its children one by one.', $this->maxNodes));
        }

        $documents = [];
        foreach ($this->documentRepository->findInFolders($withAttachments, $folderIds) as $document) {
            // The query mirrors DocumentVoter of Core: the vote covers a project's own voter.
            if (!$this->documentNormalizer->canRead($document)) {
                continue;
            }
            foreach ($document->getFolders() as $folder) {
                if ($folder instanceof Folder) {
                    $documents[(int) $folder->getId()][] = $document;
                }
            }
        }

        return $documents;
    }

    /**
     * @param array<int, list<Folder|Tag>> $children children by parent id, for the tags whose children are loaded
     * @param list<string>|null            $locales
     */
    private function tag(Tag $tag, array $children, ?array $locales): AdminTagExport
    {
        $id = (int) $tag->getId();
        /** @var list<Tag>|null $tagChildren children of a tag are tags */
        $tagChildren = $children[$id] ?? null;

        return new AdminTagExport(
            AdminTag::fromEntity($tag, $this->documentNormalizer, $locales),
            null !== $tagChildren ? array_map(fn (Tag $child) => $this->tag($child, $children, $locales), $tagChildren) : null,
        );
    }

    /**
     * @param array<int, list<Folder|Tag>> $children  children by parent id, for the folders whose children are loaded
     * @param array<int, list<Document>>   $documents readable documents by folder id
     * @param list<string>|null            $locales
     */
    private function folder(Folder $folder, array $children, array $documents, ?array $locales): AdminFolderExport
    {
        $id = (int) $folder->getId();
        /** @var list<Folder>|null $folderChildren children of a folder are folders */
        $folderChildren = $children[$id] ?? null;

        return new AdminFolderExport(
            AdminFolder::fromEntity($folder, $locales),
            array_map(fn (Document $document) => $this->documentNormalizer->toResource($document, $locales), $documents[$id] ?? []),
            null !== $folderChildren ? array_map(fn (Folder $child) => $this->folder($child, $children, $documents, $locales), $folderChildren) : null,
        );
    }
}
