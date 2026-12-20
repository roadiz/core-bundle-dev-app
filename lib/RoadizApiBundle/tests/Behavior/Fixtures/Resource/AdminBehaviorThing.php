<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\Resource;

use RZ\Roadiz\ApiBundle\Admin\Resource\AdminResourceInterface;
use RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\Entity\BehaviorThing;
use Symfony\Component\Serializer\Attribute\Ignore;

final readonly class AdminBehaviorThing implements AdminResourceInterface
{
    /**
     * @param array<string, array{title: string}> $translations
     */
    public function __construct(
        private BehaviorThing $thing,
        public int $id,
        public string $title,
        public array $translations,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): BehaviorThing
    {
        return $this->thing;
    }
}
