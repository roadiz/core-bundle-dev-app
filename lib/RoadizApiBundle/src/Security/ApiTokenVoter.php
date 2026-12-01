<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Security;

use RZ\Roadiz\ApiBundle\Entity\ApiToken;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Votes on the current user's own personal tokens (`me/tokens`).
 *
 * - VIEW_OWN: the token belongs to the current user;
 * - REVOKE_OWN: the same, and a read-only token may only revoke itself (`rz auth logout`):
 *   revoking another token requires a writable one.
 *
 * @extends Voter<string, ApiToken>
 */
final class ApiTokenVoter extends Voter
{
    public const string VIEW_OWN = 'VIEW_OWN';
    public const string REVOKE_OWN = 'REVOKE_OWN';

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return $subject instanceof ApiToken && \in_array($attribute, [self::VIEW_OWN, self::REVOKE_OWN], true);
    }

    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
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

        // Read-only token: only the token serving the request.
        return null !== $subject->getId() && $subject->getId() === ($attributes[AdminAuthentication::TOKEN_ID] ?? null);
    }
}
