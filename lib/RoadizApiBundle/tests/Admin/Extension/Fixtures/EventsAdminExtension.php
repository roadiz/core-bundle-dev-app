<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Admin\Extension\Fixtures;

use RZ\Roadiz\ApiBundle\Admin\Extension\AdminExtensionInterface;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;

/**
 * Test admin extension: `events` for ROLE_ACCESS_NODES, `places` for ROLE_ACCESS_TAGS.
 */
final readonly class EventsAdminExtension implements AdminExtensionInterface
{
    public function __construct(
        private ActorAuthorizationChecker $authorizationChecker,
    ) {
    }

    #[\Override]
    public function getName(): string
    {
        return 'test_events';
    }

    #[\Override]
    public function getVersion(): string
    {
        return '1.2.0';
    }

    #[\Override]
    public function getCreatableEntities(Actor $actor): array
    {
        return array_keys(array_filter(
            ['places' => 'ROLE_ACCESS_TAGS', 'events' => 'ROLE_ACCESS_NODES'],
            fn (string $role) => $this->authorizationChecker->isGranted($actor, $role),
        ));
    }
}
