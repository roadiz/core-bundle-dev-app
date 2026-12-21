<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminGroup;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminGroupImport;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Repository\GroupRepository;
use RZ\Roadiz\CoreBundle\User\UserGroupManager;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Group import and export, in the JSON format of the back-office (UserGroupManager):
 *
 * - `GET /api/admin/groups/export`: every group with its name and roles, as an attachment;
 * - `POST /api/admin/groups/import` `{groups}`: creates the new groups and gives the existing ones the roles they lack,
 *   all or none (an invalid entry is a 422, nothing saved), 200 with the imported groups. See AdminDryRun.
 *
 * @implements ProcessorInterface<AdminGroupImport|null, AdminGroupImport|JsonResponse>
 */
final readonly class GroupTransferProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private UserGroupManager $groupManager,
        private GroupRepository $groupRepository,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminGroupImport|JsonResponse
    {
        $actor = $this->adminAuthentication->getActor();
        if (!$data instanceof AdminGroupImport) {
            return new JsonResponse($this->groupManager->export($actor), 200, [
                'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, \sprintf('groups_%s.json', date('YmdHi'))),
            ], true);
        }
        $json = json_encode($data->groups, \JSON_THROW_ON_ERROR);

        return AdminDryRun::run(
            $context,
            fn () => $this->groupManager->checkImport($actor, $json),
            fn () => new AdminGroupImport(array_map(
                fn (Group $group) => AdminGroup::fromEntity($group, $this->groupRepository->countMembers($group)),
                $this->groupManager->import($actor, $json),
            )),
        );
    }
}
