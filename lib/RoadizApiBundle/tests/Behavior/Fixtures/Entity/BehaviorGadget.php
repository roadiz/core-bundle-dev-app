<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;

/**
 * Behaviour test fixture: a third-party entity with logs and translations handled by
 * BehaviorGadgetTranslationsHandler, on the generic path (the processor flushes and logs).
 */
#[ORM\Entity, ORM\Table(name: 'api_test_behavior_gadgets')]
class BehaviorGadget implements PersistableInterface
{
    #[ORM\Id, ORM\Column, ORM\GeneratedValue]
    public ?int $id = null;

    #[ORM\Column]
    public string $title = '';

    /**
     * @var array<string, array{title: string}> by locale
     */
    #[ORM\Column(type: Types::JSON)]
    public array $translations = [];

    #[\Override]
    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTitle(): string
    {
        return $this->title;
    }
}
