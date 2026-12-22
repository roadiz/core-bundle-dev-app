<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminNodeTrashEmpty;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Node\TrashManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * `POST /api/admin/nodes/trash/empty`: TrashManager removes up to `?limit` deleted root nodes (all by default) with
 * their descendants, deleted roots holding a user chroot excepted. See AdminDryRun: the dry run counts the trash and
 * warns about the roots kept for a chroot.
 *
 * @implements ProcessorInterface<null, AdminNodeTrashEmpty|JsonResponse>
 *
 * @internal
 */
final readonly class NodeTrashEmptyProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private TrashManager $trashManager,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminNodeTrashEmpty|JsonResponse
    {
        $request = $context['request'] ?? null;
        $limit = $request instanceof Request ? $request->query->get('limit') : null;
        if (null !== $limit && 1 !== preg_match('/^[1-9]\d{0,8}$/', (string) $limit)) {
            throw new BadRequestHttpException('"limit" must be a positive integer.');
        }
        $actor = $this->adminAuthentication->getActor();

        return AdminDryRun::run(
            $context,
            fn () => $this->trashManager->check($actor),
            fn () => new AdminNodeTrashEmpty($this->trashManager->emptyTrash($actor, null !== $limit ? (int) $limit : null)),
        );
    }
}
