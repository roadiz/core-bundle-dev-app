<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Bulk;

use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\ApiBundle\Repository\AdminDocumentRepository;
use RZ\Roadiz\CoreBundle\Document\DocumentFolderLinker;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Repository\FolderRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\DocumentVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\FolderVoter;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Adds the documents of the `Document` listing to folders (`link_folders`) or removes them (`unlink_folders`),
 * through DocumentFolderLinker, as the back-office bulk folder actions. `parameters.folders` lists folder ids: an
 * unreadable folder is a 404, a folder the actor may not attach to (FolderVoter::ATTACH) a 403. Each document needs
 * DocumentVoter::EDIT.
 *
 * @experimental the contract may still change
 *
 * @internal
 */
final readonly class DocumentFolderBulkAction implements AdminBulkActionInterface
{
    public function __construct(
        private DocumentFolderLinker $linker,
        private ActorAuthorizationChecker $authorizationChecker,
        private AdminDocumentRepository $documentRepository,
        private FolderRepository $folderRepository,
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
    public static function getNames(): array
    {
        return ['link_folders', 'unlink_folders'];
    }

    #[\Override]
    public function resolveParameters(Actor $actor, string $name, array $parameters): array
    {
        $ids = $parameters['folders'] ?? null;
        if (!\is_array($ids) || [] === $ids || !array_is_list($ids)) {
            throw new UnprocessableEntityHttpException('"parameters.folders" must be a non-empty list of folder ids.');
        }
        $folders = [];
        foreach ($ids as $id) {
            $id = AdminQueryFilters::itemId($id) ?? throw new UnprocessableEntityHttpException('"parameters.folders" must be a non-empty list of folder ids.');
            $folder = $this->folderRepository->find($id);
            if (null === $folder || !$this->authorizationChecker->isGranted($actor, FolderVoter::READ, $folder)) {
                throw new NotFoundHttpException('Folder not found.');
            }
            // Voted before any document, as the linker does.
            $this->authorizationChecker->denyAccessUnlessGranted($actor, FolderVoter::ATTACH, $folder);
            $folders[] = $folder;
        }

        return ['link' => 'link_folders' === $name, 'folders' => $folders];
    }

    #[\Override]
    public function findReadable(Actor $actor, array $ids): array
    {
        // As the document item: READ, and READ_PRIVATE for a private document.
        return array_values(array_filter(
            $this->documentRepository->findByIds($ids),
            fn (Document $document) => $this->authorizationChecker->isGranted($actor, DocumentVoter::READ, $document)
                && (!$document->isPrivate() || $this->authorizationChecker->isGranted($actor, DocumentVoter::READ_PRIVATE, $document)),
        ));
    }

    #[\Override]
    public function isGranted(Actor $actor, object $item, array $parameters): bool
    {
        return $this->authorizationChecker->isGranted($actor, DocumentVoter::EDIT, $item);
    }

    #[\Override]
    public function check(Actor $actor, array $items, array $parameters): CheckResult
    {
        [$link, $folders] = self::parameters($parameters);

        return $link
            ? $this->linker->checkLink($actor, self::documents($items), $folders)
            : $this->linker->checkUnlink($actor, self::documents($items), $folders);
    }

    #[\Override]
    public function apply(Actor $actor, array $items, array $parameters): void
    {
        [$link, $folders] = self::parameters($parameters);
        if ($link) {
            $this->linker->link($actor, self::documents($items), $folders);
        } else {
            $this->linker->unlink($actor, self::documents($items), $folders);
        }
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return array{bool, list<Folder>} link (else unlink) and folders
     */
    private static function parameters(array $parameters): array
    {
        $folders = $parameters['folders'] ?? null;
        \assert(\is_array($folders) && array_is_list($folders));

        return [true === ($parameters['link'] ?? null), array_map(fn (mixed $folder) => $folder instanceof Folder ? $folder : throw new \LogicException('Not a folder.'), $folders)];
    }

    /**
     * @param list<object> $items
     *
     * @return list<Document>
     */
    private static function documents(array $items): array
    {
        return array_map(fn (object $item) => $item instanceof Document ? $item : throw new \LogicException('Not a document.'), $items);
    }
}
