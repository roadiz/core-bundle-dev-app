<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\Entity\BehaviorThing;
use RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\Resource\AdminBehaviorThing;

/**
 * @implements ProviderInterface<AdminBehaviorThing>
 */
final readonly class BehaviorThingProvider implements ProviderInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?AdminBehaviorThing
    {
        $id = $uriVariables['id'] ?? null;
        $thing = is_numeric($id) ? $this->entityManager->find(BehaviorThing::class, (int) $id) : null;

        return null !== $thing ? new AdminBehaviorThing($thing, (int) $thing->id, $thing->title, $thing->translations) : null;
    }
}
