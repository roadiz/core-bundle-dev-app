<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\Resource;

use RZ\Roadiz\ApiBundle\Admin\Resource\AdminResourceInterface;
use RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\Entity\BehaviorGadget;
use Symfony\Component\Serializer\Attribute\Ignore;

final readonly class AdminBehaviorGadget implements AdminResourceInterface
{
    /**
     * @param array<string, array{title: string}> $translations
     */
    public function __construct(
        private BehaviorGadget $gadget,
        public string $id,
        public array $translations,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): BehaviorGadget
    {
        return $this->gadget;
    }
}
