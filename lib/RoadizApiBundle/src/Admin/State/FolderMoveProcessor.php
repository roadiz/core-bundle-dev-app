<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Document\AdminFolderReferences;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminFolder;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminFolderMoveInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Folder\FolderManager;
use RZ\Roadiz\CoreBundle\Model\LeafMoveInput;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * `POST /api/admin/folders/{id}/move`: FolderManager::move, 200 with the folder. An unreadable parent or sibling is a
 * 404. See AdminDryRun.
 *
 * @implements ProcessorInterface<AdminFolderMoveInput, AdminFolder|JsonResponse>
 *
 * @internal
 */
final readonly class FolderMoveProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private FolderManager $folderManager,
        private AdminFolderReferences $folderReferences,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminFolder|JsonResponse
    {
        $previous = $context['previous_data'] ?? null;
        if (!$data instanceof AdminFolderMoveInput || !$previous instanceof AdminFolder) {
            throw new \LogicException(\sprintf('Expected %s on a folder.', AdminFolderMoveInput::class));
        }
        $actor = $this->adminAuthentication->getActor();
        $folder = $previous->getEntity();
        $parent = $folder->getParent();
        /** @var LeafMoveInput<Folder> $input */
        $input = new LeafMoveInput(
            match ($data->parent) {
                AdminFolderMoveInput::CURRENT_PARENT => $parent instanceof Folder ? $parent : null,
                null => null,
                default => $this->folderReferences->get($data->parent),
            },
            $data->position,
            null !== $data->after ? $this->folderReferences->get($data->after) : null,
            null !== $data->before ? $this->folderReferences->get($data->before) : null,
        );

        return AdminDryRun::run(
            $context,
            fn () => $this->folderManager->checkMove($actor, $folder, $input),
            fn () => AdminFolder::fromEntity($this->folderManager->move($actor, $folder, $input)),
        );
    }
}
