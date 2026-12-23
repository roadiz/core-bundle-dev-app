<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminApiToken;
use RZ\Roadiz\ApiBundle\Repository\ApiTokenRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Revokes one of the current user's personal tokens (`DELETE /api/admin/me/tokens/{id}`), voted REVOKE_OWN by the
 * operation, with every token of its session, and logs it on the user. `dryRun=1` only answers the planned change.
 *
 * @implements ProcessorInterface<AdminApiToken, JsonResponse|null>
 *
 * @internal
 */
final readonly class ApiTokenRevokeProcessor implements ProcessorInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private ApiTokenRepository $apiTokenRepository,
        private TransactionRunner $transactionRunner,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ?JsonResponse
    {
        $user = $this->adminAuthentication->getUser();
        if (!$data instanceof AdminApiToken || $data->getEntity()->getUser()->getId() !== $user->getId()) {
            throw new \LogicException('Only a personal token of the current user can be revoked here.');
        }
        $token = $data->getEntity();

        return AdminDryRun::run(
            $context,
            fn () => new CheckResult(changes: [
                \sprintf('users/%d/tokens/%d', $user->getId(), $token->getId()) => ['from' => $token->getName(), 'to' => null],
            ]),
            function () use ($token, $user): null {
                $this->transactionRunner->run(function () use ($token, $user): void {
                    $this->apiTokenRepository->revokeSession($token);
                    $this->logger->info($this->translator->trans('api_token.%name%.revoked', [
                        '%name%' => $token->getName(),
                    ]), ['entity' => $user]);
                });

                return null;
            },
        );
    }
}
