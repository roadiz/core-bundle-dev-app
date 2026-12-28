<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminUserApiToken;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\ApiBundle\Token\ApiTokenRevoker;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Revokes a personal token of any user (`DELETE /api/admin/users/{id}/tokens/{tokenId}`), voted ADMINISTER by the
 * operation, with every token of its session, and logs it on the user. `dryRun=1` only answers the planned change.
 *
 * @implements ProcessorInterface<AdminUserApiToken, JsonResponse|null>
 *
 * @internal
 */
final readonly class UserApiTokenRevokeProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private ApiTokenRevoker $revoker,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ?JsonResponse
    {
        if (!$data instanceof AdminUserApiToken) {
            throw new \LogicException('Only a personal token can be revoked here.');
        }
        $token = $data->getEntity();

        return AdminDryRun::run(
            $context,
            fn () => new CheckResult(changes: [
                \sprintf('users/%d/tokens/%d', $data->user, $data->id) => ['from' => $token->getName(), 'to' => null],
            ]),
            function () use ($token): null {
                $this->revoker->revokeOfUser($this->adminAuthentication->getActor(), $token);

                return null;
            },
        );
    }
}
