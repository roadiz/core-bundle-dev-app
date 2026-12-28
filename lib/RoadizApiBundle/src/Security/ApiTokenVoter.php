<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Security;

use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Votes on personal tokens.
 *
 * - VIEW_OWN: the token belongs to the current user (`me/tokens`);
 * - REVOKE_OWN: the same, and a read-only token may only revoke itself, or its session (logout):
 *   revoking another token requires a writable one;
 * - ADMINISTER: any user's token (`users/{id}/tokens`), superadmins only (ROLE_SUPERADMIN, never granted to a token
 *   without administration).
 *
 * @extends Voter<string, ApiToken>
 *
 * @internal
 */
final class ApiTokenVoter extends Voter
{
    public const string VIEW_OWN = 'VIEW_OWN';
    public const string REVOKE_OWN = 'REVOKE_OWN';
    public const string ADMINISTER = 'ADMINISTER';

    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
    ) {
    }

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return $subject instanceof ApiToken && \in_array($attribute, [self::VIEW_OWN, self::REVOKE_OWN, self::ADMINISTER], true);
    }

    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        if (self::ADMINISTER === $attribute) {
            return $this->accessDecisionManager->decide($token, ['ROLE_SUPERADMIN']);
        }

        $user = $token->getUser();
        if (!$user instanceof User || null === $user->getId() || $subject->getUser()->getId() !== $user->getId()) {
            return false;
        }
        if (self::VIEW_OWN === $attribute) {
            return true;
        }

        $attributes = $token->getAttributes();
        if (false === ($attributes[AdminAuthentication::READ_ONLY] ?? false)) {
            return true;
        }

        // Read-only token: only the token serving the request, or the one that has just replaced it.
        return $subject->isOfSession($attributes[AdminAuthentication::TOKEN_ID] ?? null, $attributes[AdminAuthentication::TOKEN_FAMILY] ?? null);
    }
}
