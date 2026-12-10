<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\DependencyInjection\Fixtures;

use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingInterface;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Security\Actor;

class PlainNodeListing implements AdminListingInterface
{
    #[\Override]
    public static function getResourceClass(): string
    {
        return Node::class;
    }

    #[\Override]
    public static function getOperation(): ?string
    {
        return null;
    }

    #[\Override]
    public function getLabel(): string
    {
        return 'Nodes';
    }

    #[\Override]
    public function getDescription(): string
    {
        return '';
    }

    #[\Override]
    public function getFilters(): array
    {
        return [];
    }

    #[\Override]
    public function isGranted(Actor $actor): bool
    {
        return true;
    }

    #[\Override]
    public function count(Actor $actor, array $filters): int
    {
        return 0;
    }

    #[\Override]
    public function page(Actor $actor, array $filters, int $offset, int $limit): array
    {
        return [[], 0];
    }

    #[\Override]
    public function row(object|array $item): array
    {
        return ['id' => 0, 'label' => ''];
    }
}
