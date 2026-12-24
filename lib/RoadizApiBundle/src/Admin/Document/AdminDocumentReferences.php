<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Document;

use RZ\Roadiz\ApiBundle\Repository\AdminDocumentRepository;
use RZ\Roadiz\CoreBundle\Entity\Document;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Ordered document ids of a write body, replacing a list of documents: documents already in the list
 * are kept, readable or not (clients send back the ids of opaque references); an added document must exist and be
 * readable, else a 404. Voting on the added ones (DocumentVoter::ATTACH) is left to the Core service.
 */
final readonly class AdminDocumentReferences
{
    public function __construct(
        private AdminDocumentRepository $documentRepository,
        private AdminDocumentNormalizer $documentNormalizer,
    ) {
    }

    /**
     * @param array<Document> $current documents of the list
     * @param string          $field   property of the body holding the ids, named by the errors
     *
     * @return list<Document> the documents of these ids, in their order
     *
     * @throws UnprocessableEntityHttpException when the value is not a list of ids
     * @throws NotFoundHttpException            when an added document does not exist or is not readable
     */
    public function list(mixed $ids, array $current, string $field = 'documents'): array
    {
        if (!\is_array($ids) || !array_is_list($ids)) {
            throw new UnprocessableEntityHttpException(\sprintf('"%s" must be a list of document ids.', $field));
        }
        $linked = [];
        foreach ($current as $document) {
            $linked[(int) $document->getId()] = $document;
        }
        $documents = [];
        foreach ($ids as $id) {
            if (!\is_int($id)) {
                throw new UnprocessableEntityHttpException(\sprintf('"%s" must be a list of document ids.', $field));
            }
            $document = $linked[$id] ?? $this->documentRepository->findOneById($id);
            if (null === $document || (!isset($linked[$id]) && !$this->documentNormalizer->canRead($document))) {
                throw new NotFoundHttpException(\sprintf('Document %d not found.', $id));
            }
            $documents[] = $document;
        }

        return $documents;
    }
}
