<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminCustomForm;
use RZ\Roadiz\ApiBundle\Repository\AdminCustomFormRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Repository\CustomFormAnswerRepository;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\CustomFormVoter;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * `GET /api/admin/custom_forms[/{id}]`: custom forms; the item is null (404) unless CustomFormVoter::READ is granted.
 * Filters: `search`, `order[…]`.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminCustomForm>
 *
 * @internal
 */
final readonly class CustomFormProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private AdminCustomFormRepository $repository,
        private CustomFormAnswerRepository $answerRepository,
        private AdminListingCollection $collection,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminCustomForm>|AdminCustomForm|null
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator|AdminCustomForm|null
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();

        if (!$operation instanceof CollectionOperationInterface) {
            $id = AdminQueryFilters::itemId($uriVariables['id'] ?? null);
            $customForm = null !== $id ? $this->repository->find($id) : null;

            return $customForm instanceof CustomForm && $this->authorizationChecker->isGranted(CustomFormVoter::READ, $customForm)
                ? AdminCustomForm::fromEntity($customForm, $this->answerRepository->countByCustomForm($customForm))
                : null;
        }

        return $this->collection->provide($operation, $context, function (object|array $customForm): AdminCustomForm {
            \assert($customForm instanceof CustomForm);

            // ponytail: one count query per listed form, as groups; batch the page counts if forms grow numerous.
            return AdminCustomForm::fromEntity($customForm, $this->answerRepository->countByCustomForm($customForm), false);
        });
    }
}
