<?php

declare(strict_types=1);

namespace App\Entity;

use App\GeneratedEntity\NSPage;
use App\Repository\PositionedPageUserRepository;
use Doctrine\ORM\Mapping as ORM;
use RZ\Roadiz\Core\AbstractEntities\PersistableInterface;
use RZ\Roadiz\Core\AbstractEntities\PositionedInterface;
use RZ\Roadiz\Core\AbstractEntities\PositionedTrait;
use RZ\Roadiz\Core\AbstractEntities\SequentialIdTrait;
use RZ\Roadiz\CoreBundle\Entity\User;

#[ORM\Entity(repositoryClass: PositionedPageUserRepository::class),
    ORM\Table(name: 'positioned_page_user'),
    ORM\HasLifecycleCallbacks,
    ORM\Index(columns: ['position'], name: 'ppu_position'),
    ORM\Index(columns: ['node_source_id', 'position'], name: 'ppu_node_source_id_position'),]
class PositionedPageUser implements PositionedInterface, PersistableInterface
{
    use SequentialIdTrait;
    use PositionedTrait;

    #[ORM\ManyToOne(targetEntity: NSPage::class, inversedBy: 'usersProxy')]
    #[ORM\JoinColumn(name: 'node_source_id', onDelete: 'CASCADE')]
    private ?NSPage $nodeSource = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', onDelete: 'CASCADE')]
    private ?User $user = null;

    public function getNodeSource(): ?NSPage
    {
        return $this->nodeSource;
    }

    public function setNodeSource(?NSPage $nodeSource): PositionedPageUser
    {
        $this->nodeSource = $nodeSource;

        return $this;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): PositionedPageUser
    {
        $this->user = $user;

        return $this;
    }
}
