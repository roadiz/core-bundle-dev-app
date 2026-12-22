<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminSetting;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminSettingImport;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Repository\SettingGroupRepository;
use RZ\Roadiz\CoreBundle\Setting\SettingManager;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Setting import and export, in the JSON format of the back-office (SettingManager), never with a value:
 *
 * - `GET /api/admin/settings/export[?group={id}]`: the settings of a group (unknown: 404), or every setting, as an
 *   attachment, without values;
 * - `POST /api/admin/settings/import` `{settings}`: creates or updates every setting and group of the entries, all or
 *   none (an invalid entry is a 422, nothing saved), 200 with the imported settings. See AdminDryRun.
 *
 * @implements ProcessorInterface<AdminSettingImport|null, AdminSettingImport|JsonResponse>
 *
 * @internal
 */
final readonly class SettingTransferProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private SettingManager $settingManager,
        private SettingGroupRepository $groupRepository,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminSettingImport|JsonResponse
    {
        $actor = $this->adminAuthentication->getActor();
        if (!$data instanceof AdminSettingImport) {
            $request = $context['request'] ?? null;
            $groupId = AdminQueryFilters::string($request instanceof Request ? $request->query->all() : [], 'group');
            $group = null;
            if (null !== $groupId) {
                $id = AdminQueryFilters::id($groupId);
                $group = $this->groupRepository->find($id) ?? throw new NotFoundHttpException(\sprintf('Setting group %d not found.', $id));
            }

            return new JsonResponse($this->settingManager->export($actor, $group), 200, [
                'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, \sprintf('settings_%s.json', date('YmdHi'))),
            ], true);
        }
        $json = json_encode($data->settings, \JSON_THROW_ON_ERROR);

        return AdminDryRun::run(
            $context,
            fn () => $this->settingManager->checkImport($actor, $json),
            fn () => new AdminSettingImport(array_map(AdminSetting::fromEntity(...), $this->settingManager->import($actor, $json))),
        );
    }
}
