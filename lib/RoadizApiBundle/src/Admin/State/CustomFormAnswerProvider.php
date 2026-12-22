<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Document\AdminDocumentNormalizer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminCustomFormAnswer;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminCustomFormAnswerExport;
use RZ\Roadiz\ApiBundle\Repository\AdminCustomFormAnswerRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Repository\CustomFormRepository;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\CustomFormAnswerVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\CustomFormVoter;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Custom form answers, personal data:
 *
 * - `GET /api/admin/custom_forms/{id}/answers`: the answers of the custom form (CustomFormAnswerListing, its
 *   `customForm` filter taken from the path: 404 unless the custom form is readable), without their values;
 * - `GET /api/admin/custom_form_answers/{id}`: the answer with its values, null (404) unless
 *   CustomFormAnswerVoter::READ is granted;
 * - `GET /api/admin/custom_forms/{id}/answers/export`: the custom form to export, null (404) unless readable.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminCustomFormAnswer|AdminCustomFormAnswerExport>
 *
 * @internal
 */
final readonly class CustomFormAnswerProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private AdminCustomFormAnswerRepository $answerRepository,
        private CustomFormRepository $customFormRepository,
        private AdminDocumentNormalizer $documentNormalizer,
        private AdminListingCollection $collection,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminCustomFormAnswer>|AdminCustomFormAnswer|AdminCustomFormAnswerExport|null
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator|AdminCustomFormAnswer|AdminCustomFormAnswerExport|null
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();
        $id = AdminQueryFilters::itemId($uriVariables['id'] ?? null);

        if ($operation instanceof CollectionOperationInterface) {
            // The custom form of the path, whatever the query says: the listing votes on it (404).
            $filters = \is_array($context['filters'] ?? null) ? $context['filters'] : [];
            $filters['customForm'] = null !== $id ? (string) $id : throw new NotFoundHttpException('Custom form not found.');

            return $this->collection->provide($operation, ['filters' => $filters] + $context, function (object|array $answer): AdminCustomFormAnswer {
                \assert($answer instanceof CustomFormAnswer);

                return AdminCustomFormAnswer::fromEntity($answer);
            });
        }

        if (AdminCustomFormAnswerExport::class === $operation->getClass()) {
            $customForm = null !== $id ? $this->customFormRepository->find($id) : null;

            return $customForm instanceof CustomForm && $this->authorizationChecker->isGranted(CustomFormVoter::READ, $customForm)
                ? new AdminCustomFormAnswerExport($customForm, (int) $customForm->getId())
                : null;
        }

        $answer = null !== $id ? $this->answerRepository->find($id) : null;

        return $answer instanceof CustomFormAnswer && $this->authorizationChecker->isGranted(CustomFormAnswerVoter::READ, $answer)
            ? AdminCustomFormAnswer::fromEntity($answer, $this->documentNormalizer)
            : null;
    }
}
