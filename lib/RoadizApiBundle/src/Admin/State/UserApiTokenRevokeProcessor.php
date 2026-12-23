<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminUserApiToken;
use RZ\Roadiz\ApiBundle\Repository\ApiTokenRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Contracts\Translation\TranslatorInterface;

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
        private ActorAuthorizationChecker $authorizationChecker,
        private ApiTokenRepository $apiTokenRepository,
        private TransactionRunner $transactionRunner,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ?JsonResponse
    {
        if (!$data instanceof AdminUserApiToken) {
            throw new \LogicException('Only a personal token can be revoked here.');
        }
        $token = $data->getEntity();
        $user = $token->getUser();

        return AdminDryRun::run(
            $context,
            fn () => new CheckResult(changes: [
                \sprintf('users/%d/tokens/%d', $data->user, $data->id) => ['from' => $token->getName(), 'to' => null],
            ]),
            function () use ($token, $user): null {
                $this->authorizationChecker->denyUnlessWritable($this->adminAuthentication->getActor());
                $this->transactionRunner->run(function () use ($token, $user): void {
                    $this->apiTokenRepository->revokeSession($token);
                    $this->logger->info($this->translator->trans('api_token.%name%.of.%user%.revoked', [
                        '%name%' => $token->getName(),
                        '%user%' => $user->getUsername(),
                    ]), ['entity' => $user]);
                });

                return null;
            },
        );
    }
}
