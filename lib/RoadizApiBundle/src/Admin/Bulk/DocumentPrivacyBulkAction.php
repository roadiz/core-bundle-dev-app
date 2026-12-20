<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Bulk;

use RZ\Roadiz\ApiBundle\Repository\AdminDocumentRepository;
use RZ\Roadiz\CoreBundle\Document\DocumentUpdateInput;
use RZ\Roadiz\CoreBundle\Document\DocumentUpdater;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\DocumentVoter;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * Makes the documents of the `Document` listing private (`private`) or public (`public`), through DocumentUpdater, as
 * the back-office privacy toggle: each changed document needs DocumentVoter::EDIT, READ and TOGGLE_PRIVATE
 * (ROLE_ACCESS_DOCUMENTS_PRIVACY). Documents already in this privacy are granted but left unchanged.
 *
 * @experimental the contract may still change
 */
final readonly class DocumentPrivacyBulkAction implements AdminBulkActionInterface
{
    public function __construct(
        private DocumentUpdater $updater,
        private TransactionRunner $transactionRunner,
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
        return ['private', 'public'];
    }

    #[\Override]
    public function resolveParameters(Actor $actor, string $name, array $parameters): array
    {
        return ['private' => 'private' === $name];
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
            $this->updater->check($actor, $item, self::input($item, $parameters));
        } catch (AccessDeniedException) {
            return false;
        }

        return true;
    }

    #[\Override]
    public function check(Actor $actor, array $items, array $parameters): CheckResult
    {
        $violations = new ConstraintViolationList();
        $changes = [];
        $warnings = [];
        foreach (self::documents($items) as $document) {
            $check = $this->updater->check($actor, $document, self::input($document, $parameters));
            $violations->addAll($check->violations);
            $changes = [...$changes, ...$check->changes];
            $warnings = [...$warnings, ...$check->warnings];
        }

        return new CheckResult($violations, $changes, array_values(array_unique($warnings)));
    }

    #[\Override]
    public function apply(Actor $actor, array $items, array $parameters): void
    {
        $this->transactionRunner->run(function () use ($actor, $items, $parameters): void {
            foreach (self::documents($items) as $document) {
                $this->updater->update($actor, $document, self::input($document, $parameters));
            }
        });
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private static function input(Document $document, array $parameters): DocumentUpdateInput
    {
        $input = DocumentUpdateInput::fromDocument($document);
        $input->private = true === ($parameters['private'] ?? null);

        return $input;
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
