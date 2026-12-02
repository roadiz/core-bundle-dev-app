<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Report;

use RZ\Roadiz\ApiBundle\Admin\Document\AdminDocumentNormalizer;
use RZ\Roadiz\ApiBundle\Admin\State\AdminQueryFilters;
use RZ\Roadiz\ApiBundle\Repository\AdminDocumentRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `documents_without_metadata` report: documents listed by `/api/admin/documents`
 * (ROLE_ACCESS_DOCUMENTS, private ones included, raw copies excluded, custom form attachments
 * only with ROLE_ACCESS_CUSTOMFORMS) without description or copyright in `locale`.
 */
final readonly class DocumentsWithoutMetadataReport implements AdminReportInterface
{
    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
        private AdminDocumentRepository $documentRepository,
        private TranslationRepository $translationRepository,
        private AdminDocumentNormalizer $normalizer,
    ) {
    }

    #[\Override]
    public function getKey(): string
    {
        return 'documents_without_metadata';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Documents without description or copyright';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Documents listed by /api/admin/documents without description or copyright (blank or no translation) in '
            .'`locale`, sorted by id: `id`, `label`, `filename` and `missing` (`description`, `copyright`).';
    }

    #[\Override]
    public function getParameters(): array
    {
        return [
            ['name' => 'locale', 'required' => false, 'description' => 'Translation locale (default: the default translation), see /api/admin/translations.'],
        ];
    }

    #[\Override]
    public function isGranted(): bool
    {
        return $this->authorizationChecker->isGranted('ROLE_ACCESS_DOCUMENTS');
    }

    #[\Override]
    public function run(array $filters, int $offset, int $limit): array
    {
        $locale = AdminQueryFilters::string($filters, 'locale');
        $translation = $this->translationRepository->findOneBy(null !== $locale ? ['locale' => $locale] : ['defaultTranslation' => true]);
        if (null !== $locale && null === $translation) {
            throw new BadRequestHttpException(\sprintf('Unknown locale "%s", see /api/admin/translations.', $locale));
        }
        if (null === $translation) {
            return [[], 0];
        }

        // CustomFormAnswerVoter::READ of Core only needs this role, for every answer.
        [$rows, $total] = $this->documentRepository->findWithoutMetadata(
            $this->authorizationChecker->isGranted('ROLE_ACCESS_CUSTOMFORMS'),
            (int) $translation->getId(),
            $offset,
            $limit,
        );

        // ponytail: labels lazy-load the translations of each document of the page (at most 100).
        return [array_map(fn (array $row) => [
            'id' => $row['document']->getId(),
            'label' => $this->normalizer->label($row['document']),
            'filename' => $row['document']->getFilename(),
            'missing' => array_keys(array_filter(
                ['description' => $row['description'], 'copyright' => $row['copyright']],
                // Same rule as the SQL filter: SQL TRIM only strips spaces.
                fn (?string $value) => null === $value || '' === trim($value, ' '),
            )),
        ], $rows), $total];
    }
}
