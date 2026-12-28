<?php

declare(strict_types=1);

namespace RZ\Roadiz\TwoFactorBundle\Admin;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminUser;
use RZ\Roadiz\ApiBundle\Admin\State\AdminDryRun;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\TwoFactorBundle\Security\TwoFactorResetter;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * `DELETE /api/admin/users/{id}/two_factor`: resets the two-factor authentication of the user with TwoFactorResetter
 * (USER_EDIT_SECURITY, logged, personal tokens revoked, user notified after the commit). `dryRun=1` checks only.
 *
 * Registered by RoadizTwoFactorExtension only when RoadizApiBundle is.
 *
 * @implements ProcessorInterface<AdminUser, JsonResponse|null>
 */
final readonly class AdminTwoFactorResetProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private TwoFactorResetter $twoFactorResetter,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ?JsonResponse
    {
        if (!$data instanceof AdminUser) {
            throw new \LogicException('Only the two-factor authentication of a user can be reset here.');
        }
        $actor = $this->adminAuthentication->getActor();
        $user = $data->getEntity();

        return AdminDryRun::run(
            $context,
            fn () => $this->twoFactorResetter->checkReset($actor, $user),
            function () use ($actor, $user): null {
                $this->twoFactorResetter->reset($actor, $user);

                return null;
            },
        );
    }
}
