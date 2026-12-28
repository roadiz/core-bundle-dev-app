<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\Ajax;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\CustomForm\CustomFormManager;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Model\PositionPlacement;
use RZ\Roadiz\CoreBundle\Repository\CustomFormFieldRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\CustomFormVoter;
use RZ\Roadiz\RozierBundle\Model\PositionDto;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class AjaxCustomFormFieldsController extends AbstractAjaxController
{
    public function __construct(
        private readonly CustomFormFieldRepository $customFormFieldRepository,
        ManagerRegistry $managerRegistry,
        SerializerInterface $serializer,
        TranslatorInterface $translator,
    ) {
        parent::__construct($managerRegistry, $serializer, $translator);
    }

    /**
     * Handle AJAX edition requests for CustomFormFields
     * such as coming from widgets.
     *
     * @return Response JSON response
     */
    #[Route(
        path: '/rz-admin/ajax/custom-forms/fields/edit/position',
        name: 'customFormFieldPositionAjax',
        methods: ['POST'],
        format: 'json'
    )]
    public function editAction(
        #[MapRequestPayload]
        PositionDto $positionDto,
        CustomFormManager $customFormManager,
        Actor $actor,
    ): Response {
        $this->validateCsrfToken($positionDto->csrfToken);

        $field = $this->customFormFieldRepository->find($positionDto->id);
        if (null === $field) {
            throw $this->createNotFoundException();
        }
        // Ordering fields votes EDIT on the custom form.
        $this->denyAccessUnlessGranted(CustomFormVoter::EDIT, $field->getCustomForm());

        $placement = match (true) {
            $positionDto->firstPosition => PositionPlacement::first(),
            $positionDto->lastPosition => PositionPlacement::last(),
            null !== $positionDto->nextId => PositionPlacement::before($this->reference($positionDto->nextId)),
            null !== $positionDto->prevId => PositionPlacement::after($this->reference($positionDto->prevId)),
            default => null,
        };
        if (null !== $placement) {
            $check = $customFormManager->checkMoveField($actor, $field, $placement);
            foreach ($check->violations as $violation) {
                throw new BadRequestHttpException((string) $violation->getMessage());
            }
            $customFormManager->moveField($actor, $field, $placement);
        }

        return new JsonResponse(
            [
                'statusCode' => '200',
                'status' => 'success',
                'responseText' => $this->translator->trans('field.%name%.updated', [
                    '%name%' => $field->getName(),
                ]),
            ],
            Response::HTTP_PARTIAL_CONTENT
        );
    }

    private function reference(int $id): CustomFormField
    {
        return $this->customFormFieldRepository->find($id)
            ?? throw new BadRequestHttpException('Reference field does not exist.');
    }
}
