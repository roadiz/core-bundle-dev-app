<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\DeleteOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminSettingGroup;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminSettingGroupInput;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Setting\SettingGroupInput;
use RZ\Roadiz\CoreBundle\Setting\SettingManager;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Setting group writes through SettingManager, which votes, validates, saves and logs (see AdminDryRun):
 *
 * - `POST /api/admin/setting_groups`: create, 201 with the group;
 * - `PATCH /api/admin/setting_groups/{id}`: a merge-patch of `name` and `inMenu` (AdminMergePatch), 200 with the group;
 * - `DELETE /api/admin/setting_groups/{id}`: delete, its settings kept without group, 204.
 *
 * @implements ProcessorInterface<AdminSettingGroupInput|AdminSettingGroup, AdminSettingGroup|JsonResponse|null>
 *
 * @internal
 */
final readonly class SettingGroupProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private SettingManager $settingManager,
        private AdminMergePatch $mergePatch,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminSettingGroup|JsonResponse|null
    {
        $actor = $this->adminAuthentication->getActor();
        if ($data instanceof AdminSettingGroupInput) {
            $input = new SettingGroupInput(trim($data->name), $data->inMenu);

            return AdminDryRun::run(
                $context,
                fn () => $this->settingManager->checkCreateGroup($actor, $input),
                fn () => AdminSettingGroup::fromEntity($this->settingManager->createGroup($actor, $input)),
            );
        }
        if (!$data instanceof AdminSettingGroup) {
            throw new \LogicException(\sprintf('Expected %s or %s.', AdminSettingGroupInput::class, AdminSettingGroup::class));
        }
        $group = $data->getEntity();
        if ($operation instanceof DeleteOperationInterface) {
            return AdminDryRun::run(
                $context,
                fn () => $this->settingManager->checkDeleteGroup($actor, $group),
                function () use ($actor, $group): null {
                    $this->settingManager->deleteGroup($actor, $group);

                    return null;
                },
            );
        }
        $input = $this->mergePatch->apply(SettingGroupInput::fromSettingGroup($group), AdminMergePatch::body($context['request'] ?? null), ['name', 'inMenu']);
        $input->name = trim($input->name);

        return AdminDryRun::run(
            $context,
            fn () => $this->settingManager->checkUpdateGroup($actor, $group, $input),
            fn () => AdminSettingGroup::fromEntity($this->settingManager->updateGroup($actor, $group, $input)),
        );
    }
}
