<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use ApiPlatform\State\ProviderInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminTranslation;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;

/**
 * `GET /api/admin/translations[/{id}]`: every translation, available or not, default first.
 *
 * @implements ProviderInterface<AdminTranslation>
 *
 * @internal
 */
final readonly class TranslationProvider implements ProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private TranslationRepository $translationRepository,
        private AdminPagination $pagination,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminTranslation>|AdminTranslation|null
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator|AdminTranslation|null
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();

        if ($operation instanceof CollectionOperationInterface) {
            return $this->pagination->paginateQuery($this->translationRepository->createAllDefaultFirstQueryBuilder(), AdminTranslation::fromEntity(...), $operation, $context);
        }

        $id = $uriVariables['id'] ?? null;
        $translation = is_numeric($id) ? $this->translationRepository->find((int) $id) : null;

        return null !== $translation ? AdminTranslation::fromEntity($translation) : null;
    }
}
