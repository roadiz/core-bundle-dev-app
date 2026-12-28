<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminFolder;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminFolderInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Folder\FolderInput;
use RZ\Roadiz\CoreBundle\Folder\FolderManager;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * `POST /api/admin/folders` (root) and `POST /api/admin/folders/{id}/children` (under a readable parent):
 * FolderManager::create, 201 with the new folder. See AdminDryRun.
 *
 * @implements ProcessorInterface<AdminFolderInput, AdminFolder|JsonResponse>
 *
 * @internal
 */
final readonly class FolderCreateProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private FolderManager $folderManager,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminFolder|JsonResponse
    {
        if (!$data instanceof AdminFolderInput) {
            throw new \LogicException(\sprintf('Expected %s.', AdminFolderInput::class));
        }
        $actor = $this->adminAuthentication->getActor();
        $previous = $context['previous_data'] ?? null;
        $parent = $previous instanceof AdminFolder ? $previous->getEntity() : null;
        $input = new FolderInput($data->folderName, $data->visible, $data->locked, $data->color);

        return AdminDryRun::run(
            $context,
            fn () => $this->folderManager->checkCreate($actor, $input, $parent),
            fn () => AdminFolder::fromEntity($this->folderManager->create($actor, $input, $parent)),
        );
    }
}
