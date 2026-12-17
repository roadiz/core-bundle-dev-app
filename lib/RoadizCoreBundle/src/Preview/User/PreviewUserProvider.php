<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Preview\User;

use RZ\Roadiz\CoreBundle\Preview\PreviewResolverInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\User\UserInterface;

final readonly class PreviewUserProvider implements PreviewUserProviderInterface
{
    public function __construct(
        private PreviewResolverInterface $previewResolver,
        private Security $security,
    ) {
    }

    #[\Override]
    public function createFromSecurity(): UserInterface
    {
        if (null === $this->security->getUser()) {
            throw new AuthenticationException('No authenticated user found to create a preview user proxy.');
        }

        if (!$this->security->isGranted($this->previewResolver->getRequiredRole())) {
            throw new AccessDeniedException(sprintf('Cannot create a preview user proxy: preview requires the "%s" role (roadiz_core.previewRequiredRoleName), add it under ROLE_BACKEND_USER in security.role_hierarchy.', $this->previewResolver->getRequiredRole()));
        }

        return new PreviewUser($this->security->getUser()->getUserIdentifier(), [
            $this->previewResolver->getRequiredRole(),
        ]);
    }
}
