<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Security;

use RZ\Roadiz\ApiBundle\Entity\InboxEntry;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Votes on the current user's own inbox (`me/inbox`): an entry (InboxEntry) or the whole inbox of
 * a user (User).
 *
 * - INBOX_VIEW_OWN: the entry or inbox belongs to the current user;
 * - INBOX_EDIT_OWN: the same, with a writable token.
 *
 * @extends Voter<string, InboxEntry|User>
 *
 * @internal
 */
final class InboxEntryVoter extends Voter
{
    public const string VIEW_OWN = 'INBOX_VIEW_OWN';
    public const string EDIT_OWN = 'INBOX_EDIT_OWN';

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return ($subject instanceof InboxEntry || $subject instanceof User)
            && \in_array($attribute, [self::VIEW_OWN, self::EDIT_OWN], true);
    }

    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        $owner = $subject instanceof InboxEntry ? $subject->getUser() : $subject;
        if (!$user instanceof User || null === $user->getId() || $owner->getId() !== $user->getId()) {
            return false;
        }

        return self::VIEW_OWN === $attribute || !Actor::fromToken($token)->readOnly;
    }
}
