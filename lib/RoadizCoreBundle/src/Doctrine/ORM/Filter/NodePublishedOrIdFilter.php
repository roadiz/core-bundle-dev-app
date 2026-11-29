<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Doctrine\ORM\Filter;

use RZ\Roadiz\CoreBundle\Doctrine\Event\QueryBuilder\QueryBuilderBuildEvent;
use RZ\Roadiz\CoreBundle\Doctrine\ORM\SimpleQueryBuilder;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Node criterion `publishedOrId => array<int>`: keeps published nodes and nodes whose id is listed.
 */
final readonly class NodePublishedOrIdFilter implements EventSubscriberInterface
{
    public const string PARAMETER = 'publishedOrId';

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            QueryBuilderBuildEvent::class => [['onNodeQueryBuilderBuild', 30]],
        ];
    }

    public function onNodeQueryBuilderBuild(QueryBuilderBuildEvent $event): void
    {
        if (!$event->supports() || Node::class !== $event->getActualEntityName() || self::PARAMETER !== $event->getProperty()) {
            return;
        }
        $simpleQB = new SimpleQueryBuilder($event->getQueryBuilder());
        $rootAlias = $simpleQB->getRootAlias();
        if (null === $rootAlias) {
            return;
        }
        $event->stopPropagation();
        $qb = $event->getQueryBuilder();
        // Ids are bound by the repository under the criterion parameter key.
        $qb->andWhere($qb->expr()->orX(
            $qb->expr()->eq($rootAlias.'.status', NodeStatus::PUBLISHED->value),
            $qb->expr()->in($rootAlias.'.id', ':'.$simpleQB->getParameterKey(self::PARAMETER))
        ));
    }
}
