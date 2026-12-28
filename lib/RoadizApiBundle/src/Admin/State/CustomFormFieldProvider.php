<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminCustomFormField;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Repository\CustomFormFieldRepository;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\CustomFormVoter;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `/api/admin/custom_form_fields/{id}`: the field, null (404) unless CustomFormVoter::READ is granted on it, which
 * needs READ on its custom form.
 *
 * @implements ProviderInterface<AdminCustomFormField>
 *
 * @internal
 */
final readonly class CustomFormFieldProvider implements ProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private CustomFormFieldRepository $repository,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?AdminCustomFormField
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();

        $id = AdminQueryFilters::itemId($uriVariables['id'] ?? null);
        $field = null !== $id ? $this->repository->find($id) : null;

        return $field instanceof CustomFormField && $this->authorizationChecker->isGranted(CustomFormVoter::READ, $field)
            ? AdminCustomFormField::fromEntity($field)
            : null;
    }
}
