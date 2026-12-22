<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Search;

use RZ\Roadiz\ApiBundle\Repository\AdminCustomFormRepository;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `custom_forms` search group: custom forms whose name or display name contains the searched
 * text (ROLE_ACCESS_CUSTOMFORMS, as CustomFormVoter::READ), as `{id, name, displayName}`, most
 * recently updated first. Answers are never searched.
 *
 * @internal
 */
final readonly class CustomFormsSearchContributor implements AdminSearchContributorInterface
{
    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
        private AdminCustomFormRepository $customFormRepository,
    ) {
    }

    #[\Override]
    public function getKey(): string
    {
        return 'custom_forms';
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Custom forms';
    }

    #[\Override]
    public function search(AdminSearchQuery $query, int $offset, int $limit): array
    {
        if (!$this->authorizationChecker->isGranted('ROLE_ACCESS_CUSTOMFORMS')) {
            return [[], 0];
        }

        [$customForms, $total] = $this->customFormRepository->search($query->search, $offset, $limit);

        return [array_map(fn (CustomForm $customForm) => [
            'id' => $customForm->getId(),
            'name' => $customForm->getName(),
            'displayName' => $customForm->getDisplayName(),
        ], $customForms), $total];
    }
}
