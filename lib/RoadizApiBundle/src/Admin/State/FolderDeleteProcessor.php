<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminFolder;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Folder\FolderManager;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * `DELETE /api/admin/folders/{id}`: FolderManager::delete, the folder and its descendants (their documents are kept),
 * 204. See AdminDryRun.
 *
 * @implements ProcessorInterface<AdminFolder, JsonResponse|null>
 *
 * @internal
 */
final readonly class FolderDeleteProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private FolderManager $folderManager,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ?JsonResponse
    {
        if (!$data instanceof AdminFolder) {
            throw new \LogicException(\sprintf('Expected %s.', AdminFolder::class));
        }
        $actor = $this->adminAuthentication->getActor();
        $folder = $data->getEntity();

        return AdminDryRun::run(
            $context,
            fn () => $this->folderManager->checkDelete($actor, $folder),
            function () use ($actor, $folder): null {
                $this->folderManager->delete($actor, $folder);

                return null;
            },
        );
    }
}
