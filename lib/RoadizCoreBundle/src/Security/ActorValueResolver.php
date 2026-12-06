<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Security;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Resolves an Actor controller argument from the security token of the request.
 * Without token, access is denied: an anonymous request never acts as the system.
 */
final readonly class ActorValueResolver implements ValueResolverInterface
{
    public function __construct(
        private TokenStorageInterface $tokenStorage,
    ) {
    }

    /**
     * @return iterable<Actor>
     */
    #[\Override]
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if (Actor::class !== $argument->getType()) {
            return [];
        }

        $token = $this->tokenStorage->getToken();
        if (null === $token) {
            throw new AccessDeniedException('An authenticated user is required.');
        }

        return [Actor::fromToken($token)];
    }
}
