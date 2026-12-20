<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\Entity\BehaviorGadget;
use RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\Resource\AdminBehaviorGadget;

/**
 * @implements ProviderInterface<AdminBehaviorGadget>
 */
final readonly class BehaviorGadgetProvider implements ProviderInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?AdminBehaviorGadget
    {
        $id = $uriVariables['id'] ?? null;
        $gadget = is_numeric($id) ? $this->entityManager->find(BehaviorGadget::class, (int) $id) : null;

        return null !== $gadget ? new AdminBehaviorGadget($gadget, (int) $gadget->id, $gadget->translations) : null;
    }
}
