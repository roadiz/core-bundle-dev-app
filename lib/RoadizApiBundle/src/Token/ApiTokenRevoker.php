<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Token;

use Psr\Log\LoggerInterface;
use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use RZ\Roadiz\ApiBundle\Repository\ApiTokenRepository;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Revokes a personal token with every token of its session, and logs it on its user. Votes nothing: callers check
 * ApiTokenVoter::REVOKE_OWN or ApiTokenVoter::ADMINISTER first.
 *
 * @internal
 */
final readonly class ApiTokenRevoker
{
    public function __construct(
        private ActorAuthorizationChecker $authorizationChecker,
        private ApiTokenRepository $apiTokenRepository,
        private TransactionRunner $transactionRunner,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
    }

    public function revokeOwn(ApiToken $token): void
    {
        $this->revoke($token, $this->translator->trans('api_token.%name%.revoked', [
            '%name%' => $token->getName(),
        ]));
    }

    /**
     * Revokes the token of any user, for a superadmin.
     */
    public function revokeOfUser(Actor $actor, ApiToken $token): void
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->revoke($token, $this->translator->trans('api_token.%name%.of.%user%.revoked', [
            '%name%' => $token->getName(),
            '%user%' => $token->getUser()->getUsername(),
        ]));
    }

    private function revoke(ApiToken $token, string $message): void
    {
        $this->transactionRunner->run(function () use ($token, $message): void {
            $this->apiTokenRepository->revokeSession($token);
            $this->logger->info($message, ['entity' => $token->getUser()]);
        });
    }
}
