<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Security;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Security\Http\Event\AuthenticationTokenCreatedEvent;

/**
 * Copies the personal token attributes of the UserBadge (ApiTokenHandler) onto the security
 * token of the `api_admin` firewall. Registered on the global dispatcher: Symfony copies it into
 * every firewall dispatcher, hence the firewall filter.
 *
 * Single enforcement point of tokens without administration: their security token is replaced by
 * one holding only the roles AdministrationRoleFilter keeps, before it reaches the token storage.
 * Every decision of the request (role hierarchy voter, voters reading the token roles,
 * ActorAuthorizationChecker, `/batch` sub-requests, bulk actions) then sees the reduced roles.
 *
 * @internal
 */
#[AsEventListener]
final readonly class AdminTokenAttributesListener
{
    private const array ATTRIBUTES = [
        AdminAuthentication::TOKEN_ID,
        AdminAuthentication::TOKEN_FAMILY,
        AdminAuthentication::TOKEN_NAME,
        AdminAuthentication::READ_ONLY,
        AdminAuthentication::NO_ADMIN,
    ];

    public function __construct(
        private AdministrationRoleFilter $administrationRoleFilter,
    ) {
    }

    public function __invoke(AuthenticationTokenCreatedEvent $event): void
    {
        $token = $event->getAuthenticatedToken();
        if (!$token instanceof PostAuthenticationToken || AdminAuthentication::FIREWALL !== $token->getFirewallName()) {
            return;
        }

        $badge = $event->getPassport()->getBadge(UserBadge::class);
        $attributes = $badge instanceof UserBadge ? ($badge->getAttributes() ?? []) : [];
        foreach (self::ATTRIBUTES as $name) {
            if (\array_key_exists($name, $attributes)) {
                $token->setAttribute($name, $attributes[$name]);
            }
        }

        if (true !== ($attributes[AdminAuthentication::NO_ADMIN] ?? false)) {
            return;
        }
        $restricted = new PostAuthenticationToken(
            // Never null on a PostAuthenticationToken: fail closed anyway.
            $token->getUser() ?? throw new \LogicException('An authenticated token has a user.'),
            $token->getFirewallName(),
            $this->administrationRoleFilter->withoutAdministration($token->getRoleNames()),
        );
        $restricted->setAttributes($token->getAttributes());
        $event->setAuthenticatedToken($restricted);
    }
}
