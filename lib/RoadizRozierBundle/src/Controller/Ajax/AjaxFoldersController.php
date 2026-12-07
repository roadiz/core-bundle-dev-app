<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller\Ajax;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Folder\FolderManager;
use RZ\Roadiz\CoreBundle\Folder\FolderMoveInput;
use RZ\Roadiz\CoreBundle\Repository\FolderRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\RozierBundle\Model\PositionDto;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class AjaxFoldersController extends AbstractAjaxController
{
    use UpdatePositionTrait;

    public function __construct(
        private readonly FolderRepository $folderRepository,
        ManagerRegistry $managerRegistry,
        SerializerInterface $serializer,
        TranslatorInterface $translator,
    ) {
        parent::__construct($managerRegistry, $serializer, $translator);
    }

    /*
     * Handle AJAX edition requests for Folder
     * such as coming from tag-tree widgets.
     */
    #[Route(
        path: '/rz-admin/ajax/folder/position',
        name: 'foldersPositionAjax',
        methods: ['POST'],
        format: 'json',
    )]
    public function editPositionAction(
        #[MapRequestPayload]
        PositionDto $positionDto,
        FolderManager $folderManager,
        Actor $actor,
    ): JsonResponse {
        $this->validateCsrfToken($positionDto->csrfToken);

        $folder = $this->folderRepository->find($positionDto->id)
            ?? throw $this->createNotFoundException('Folder '.$positionDto->id.' does not exists');
        $parent = null;
        if (null !== $positionDto->newParentId && $positionDto->newParentId > 0) {
            $parent = $this->folderRepository->find($positionDto->newParentId)
                ?? throw $this->createNotFoundException('Folder '.$positionDto->newParentId.' does not exists');
        }
        $input = $positionDto->firstPosition || $positionDto->lastPosition
            ? new FolderMoveInput($parent, $this->parsePosition($positionDto, $this->folderRepository))
            : new FolderMoveInput(
                $parent,
                after: null !== $positionDto->prevId && $positionDto->prevId > 0 ? $this->folderRepository->find($positionDto->prevId) : null,
                before: null !== $positionDto->nextId && $positionDto->nextId > 0 ? $this->folderRepository->find($positionDto->nextId) : null,
            );

        $check = $folderManager->checkMove($actor, $folder, $input);
        if (!$check->isValid()) {
            $reasons = [];
            foreach ($check->violations as $violation) {
                $reasons[] = (string) $violation->getMessage();
            }
            throw new UnprocessableEntityHttpException(implode(' ', $reasons));
        }
        $folderManager->move($actor, $folder, $input);

        return new JsonResponse(
            [
                'statusCode' => '200',
                'status' => 'success',
                'responseText' => ('Folder '.$positionDto->id.' edited '),
            ],
            Response::HTTP_PARTIAL_CONTENT
        );
    }

    #[Route(
        path: '/rz-admin/ajax/folder/search',
        name: 'foldersAjaxSearch',
        methods: ['GET'],
        format: 'json'
    )]
    public function searchAction(
        #[MapQueryParameter]
        string $search = '',
    ): JsonResponse {
        $this->denyAccessUnlessGranted('ROLE_ACCESS_DOCUMENTS');

        $responseArray = [];

        $search = strip_tags($search);
        if (empty($search)) {
            return new JsonResponse(
                [],
                Response::HTTP_OK
            );
        }

        $folders = $this->managerRegistry
                    ->getRepository(Folder::class)
                    ->searchBy(
                        $search,
                        [],
                        [],
                        10
                    );
        /** @var Folder $folder */
        foreach ($folders as $folder) {
            $responseArray[] = $folder->getFullPath();
        }

        return new JsonResponse(
            $responseArray,
            Response::HTTP_OK
        );
    }
}
