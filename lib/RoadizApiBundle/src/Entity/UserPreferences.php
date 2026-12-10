<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use RZ\Roadiz\ApiBundle\Repository\UserPreferencesRepository;
use RZ\Roadiz\CoreBundle\Entity\User;

/**
 * Back-office preferences of a user (display modes, visible filters, theme…): an opaque JSON
 * object written by administration clients, never read by the server. Deleted with the user.
 */
#[ORM\Entity(repositoryClass: UserPreferencesRepository::class),
    ORM\Table(name: 'api_user_preferences')]
class UserPreferences
{
    /**
     * @var array<string, mixed>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $preferences = [];

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        #[ORM\Id,
            ORM\OneToOne(targetEntity: User::class),
            ORM\JoinColumn(name: 'user_id', onDelete: 'CASCADE')]
        private User $user,
    ) {
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getUser(): User
    {
        return $this->user;
    }

    /**
     * @return array<string, mixed>
     */
    public function getPreferences(): array
    {
        return $this->preferences;
    }

    /**
     * @param array<string, mixed> $preferences
     */
    public function setPreferences(array $preferences): void
    {
        $this->preferences = $preferences;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
