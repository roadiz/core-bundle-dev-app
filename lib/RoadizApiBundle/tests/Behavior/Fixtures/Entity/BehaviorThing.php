<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Behavior\Fixtures\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Gedmo\Mapping\Annotation as Gedmo;
use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;
use RZ\Roadiz\CoreBundle\Entity\UserLogEntry;

/**
 * Behaviour test fixture: a third-party entity with versions (Gedmo loggable with Roadiz's UserLogEntry), logs
 * (PersistableInterface, for the Doctrine log handler) and translations (handled by BehaviorThingTranslationsHandler).
 */
#[ORM\Entity, ORM\Table(name: 'api_test_behavior_things'), Gedmo\Loggable(logEntryClass: UserLogEntry::class)]
class BehaviorThing implements PersistableInterface
{
    #[ORM\Id, ORM\Column, ORM\GeneratedValue]
    public ?int $id = null;

    #[ORM\Column, Gedmo\Versioned]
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
