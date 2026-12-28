<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Search;

use RZ\Roadiz\ApiBundle\Admin\Document\AdminDocumentNormalizer;
use RZ\Roadiz\ApiBundle\Repository\AdminDocumentRepository;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\DocumentTranslation;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `documents` search group: documents listed by `/api/admin/documents?search=` (file names,
 * embed ids, translated names, descriptions and copyrights; ROLE_ACCESS_DOCUMENTS, private ones
 * included, raw copies excluded, custom form attachments only with ROLE_ACCESS_CUSTOMFORMS), as
 * `{id, label, filename, mimeType, private}`, most recently updated first.
 *
 * @internal
 */
final readonly class DocumentsSearchContributor implements AdminSearchContributorInterface
{
    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
        private AdminDocumentRepository $documentRepository,
        private AdminDocumentNormalizer $normalizer,
    ) {
    }

    #[\Override]
    public function getKey(): string
    {
        return 'documents';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Documents';
    }

    #[\Override]
    public function search(AdminSearchQuery $query, int $offset, int $limit): array
    {
        if (!$this->authorizationChecker->isGranted('ROLE_ACCESS_DOCUMENTS')) {
            return [[], 0];
        }

        // CustomFormAnswerVoter::READ of Core only needs this role, for every answer.
        [$documents, $total] = $this->documentRepository->search($this->authorizationChecker->isGranted('ROLE_ACCESS_CUSTOMFORMS'), $query->search, $offset, $limit);

        // ponytail: labels lazy-load the translations of each document of the page (at most 100).
        return [array_map(fn (Document $document) => [
            'id' => $document->getId(),
            'label' => $this->normalizer->label($document),
            'labelLocale' => $this->normalizer->labelLocale($document),
            'matchLocale' => $query->matchLocale($document->getDocumentTranslations(), fn (DocumentTranslation $translation) => [$translation->getName(), $translation->getDescription(), $translation->getCopyright()]),
            'filename' => $document->getFilename(),
            'mimeType' => $document->getMimeType(),
            'private' => $document->isPrivate(),
        ], $documents), $total];
    }
}
