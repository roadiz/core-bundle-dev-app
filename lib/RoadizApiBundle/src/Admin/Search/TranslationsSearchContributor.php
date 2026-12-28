<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Search;

use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `translations` search group: site languages, available or not, whose name, locale or override locale contains the
 * searched text (ROLE_BACKEND_USER, as `/api/admin/translations`), as `{id, name, locale, available,
 * defaultTranslation}`, default one first, then by locale.
 *
 * @internal
 */
final readonly class TranslationsSearchContributor implements AdminSearchContributorInterface
{
    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
        private TranslationRepository $translationRepository,
    ) {
    }

    #[\Override]
    public function getKey(): string
    {
        return 'translations';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Translations';
    }

    #[\Override]
    public function search(AdminSearchQuery $query, int $offset, int $limit): array
    {
        if (!$this->authorizationChecker->isGranted('ROLE_BACKEND_USER')) {
            return [[], 0];
        }

        [$translations, $total] = $this->translationRepository->searchDefaultFirst($query->search, $offset, $limit);

        return [array_map(fn (Translation $translation) => [
            'id' => $translation->getId(),
            'name' => $translation->getName(),
            'locale' => $translation->getLocale(),
            'available' => $translation->isAvailable(),
            'defaultTranslation' => $translation->isDefaultTranslation(),
        ], $translations), $total];
    }
}
