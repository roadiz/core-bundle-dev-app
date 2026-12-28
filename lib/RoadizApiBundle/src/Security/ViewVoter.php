<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Security;

use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingRegistry;
use RZ\Roadiz\ApiBundle\Entity\View;
use RZ\Roadiz\ApiBundle\View\ViewInput;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Votes on saved views. "Listing granted" means the listing of the view is registered and isGranted() for the
 * voting user.
 *
 * - CREATE (on a ViewInput, the definition to save): listing granted, and ROLE_ACCESS_SHARED_VIEWS when shared;
 * - READ: the owner, or a shared view whose listing is granted;
 * - READ_ITEMS: READ, and the listing granted (the owner may read an unavailable view, not its items nor their count);
 * - EDIT, DELETE: the owner (even when the listing is no longer registered or granted: an unavailable view can
 *   still be fixed or deleted), or, on a shared view whose listing is granted, ROLE_ACCESS_SHARED_VIEWS.
 *
 * A view without owner (deleted user) is only granted when shared.
 *
 * @extends Voter<string, View|ViewInput>
 */
final class ViewVoter extends Voter
{
    public const string CREATE = 'CREATE';
    public const string READ = 'READ';
    public const string READ_ITEMS = 'READ_ITEMS';
    public const string EDIT = 'EDIT';
    public const string DELETE = 'DELETE';
    public const string SHARED_VIEWS_ROLE = 'ROLE_ACCESS_SHARED_VIEWS';

    public function __construct(
        private readonly AdminListingRegistry $listings,
        private readonly ActorAuthorizationChecker $authorizationChecker,
    ) {
    }

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return ($subject instanceof ViewInput && self::CREATE === $attribute)
            || ($subject instanceof View && \in_array($attribute, [self::READ, self::READ_ITEMS, self::EDIT, self::DELETE], true));
    }

    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User || null === $user->getId()) {
            return false;
        }
        $actor = Actor::fromToken($token);

        if ($subject instanceof ViewInput) {
            return true === $this->isListingGranted($actor, $subject->resourceClass, $subject->operation)
                && (!$subject->shared || $this->authorizationChecker->isGranted($actor, self::SHARED_VIEWS_ROLE));
        }

        $owned = $subject->getOwner()?->getId() === $user->getId();
        $listingGranted = $this->isListingGranted($actor, $subject->getResourceClass(), $subject->getOperation());
        if (self::READ === $attribute) {
            return $owned || ($subject->isShared() && true === $listingGranted);
        }
        if (self::READ_ITEMS === $attribute) {
            return true === $listingGranted && ($owned || $subject->isShared());
        }

        return $owned || (
            $subject->isShared()
            && true === $listingGranted
            && $this->authorizationChecker->isGranted($actor, self::SHARED_VIEWS_ROLE)
        );
    }

    /**
     * @return bool|null null when no listing is registered for the pair
     */
    private function isListingGranted(Actor $actor, string $resourceClass, ?string $operation): ?bool
    {
        return $this->listings->get($resourceClass, $operation)?->isGranted($actor);
    }
}
