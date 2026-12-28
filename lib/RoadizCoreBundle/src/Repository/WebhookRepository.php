<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Repository;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Webhook;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @method Webhook|null findOneByName(string $name)
 * @method Webhook|null find($id, $lockMode = null, $lockVersion = null)
 * @method Webhook|null findOneBy(array $criteria, array $orderBy = null)
 * @method Webhook[]    findAll()
 * @method Webhook[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 *
 * @extends EntityRepository<Webhook>
 */
final class WebhookRepository extends EntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        EventDispatcherInterface $dispatcher,
    ) {
        parent::__construct($registry, Webhook::class, $dispatcher);
    }

    /**
     * @return list<Webhook> the webhooks triggered on content changes
     */
    public function findAutomatic(): array
    {
        return array_values($this->findBy(['automatic' => true]));
    }
}
