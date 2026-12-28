<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Bulk;

use RZ\Roadiz\ApiBundle\Repository\AdminDocumentRepository;
use RZ\Roadiz\CoreBundle\Document\DocumentDeleter;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\DocumentVoter;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Deletes the documents of the `Document` listing (`delete`), with their raw copies, through DocumentDeleter, as the
 * back-office bulk deletion: each document (and its raw copy) needs DocumentVoter::DELETE. Documents still used are
 * warnings.
 *
 * @experimental the contract may still change
 *
 * @internal
 */
final readonly class DocumentDeleteBulkAction implements AdminBulkActionInterface
{
    public function __construct(
        private DocumentDeleter $deleter,
        private ActorAuthorizationChecker $authorizationChecker,
        private AdminDocumentRepository $documentRepository,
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
        return ['delete'];
    }

    #[\Override]
    public function resolveParameters(Actor $actor, string $name, array $parameters): array
    {
        return [];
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
        \assert($item instanceof Document);
        try {
            $this->deleter->check($actor, $item);
        } catch (AccessDeniedException) {
            return false;
        }

        return true;
    }

    #[\Override]
    public function check(Actor $actor, array $items, array $parameters): CheckResult
    {
        return $this->deleter->checkMany($actor, self::documents($items));
    }

    #[\Override]
    public function apply(Actor $actor, array $items, array $parameters): void
    {
        $this->deleter->deleteMany($actor, self::documents($items));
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
