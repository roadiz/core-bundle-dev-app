<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminFolder;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Folder\FolderInput;
use RZ\Roadiz\CoreBundle\Folder\FolderManager;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * `PATCH /api/admin/folders/{id}`: a merge-patch of `folderName`, `visible`, `locked` and `color` (AdminMergePatch),
 * FolderManager::update, 200 with the folder. See AdminDryRun.
 *
 * @implements ProcessorInterface<AdminFolder, AdminFolder|JsonResponse>
 *
 * @internal
 */
final readonly class FolderPatchProcessor implements ProcessorInterface
{
    private const array FIELDS = ['folderName', 'visible', 'locked', 'color'];

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private FolderManager $folderManager,
        private AdminMergePatch $mergePatch,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminFolder|JsonResponse
    {
        if (!$data instanceof AdminFolder) {
            throw new \LogicException(\sprintf('Expected %s.', AdminFolder::class));
        }
        $actor = $this->adminAuthentication->getActor();
        $folder = $data->getEntity();
        $input = $this->mergePatch->apply(FolderInput::fromFolder($folder), AdminMergePatch::body($context['request'] ?? null), self::FIELDS);

        return AdminDryRun::run(
            $context,
            fn () => $this->folderManager->checkUpdate($actor, $folder, $input),
            fn () => AdminFolder::fromEntity($this->folderManager->update($actor, $folder, $input)),
        );
    }
}
