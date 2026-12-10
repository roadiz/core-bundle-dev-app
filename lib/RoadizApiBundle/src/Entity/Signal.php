<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use RZ\Roadiz\ApiBundle\Inbox\InboxPriority;
use RZ\Roadiz\ApiBundle\Repository\SignalRepository;
use RZ\Roadiz\ApiBundle\Signal\SignalFrequency;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\User;

/**
 * A saved view that should stay empty: evaluated for each recipient, with the recipient's rights, it raises an
 * inbox entry (type `signal`, source: the view) while the listing has items for them.
 *
 * Recipients are the targeted users and members of the targeted groups (set by whoever edits the signal), and the
 * users who subscribed, minus the users who muted it. Subscribing and muting are each user's own choice, kept when
 * the targets change.
 */
#[ORM\Entity(repositoryClass: SignalRepository::class),
    ORM\Table(name: 'api_signals'),
    ORM\Index(columns: ['next_run_at'], name: 'idx_api_signals_next_run')]
class Signal
{
    #[ORM\Id, ORM\Column(type: Types::INTEGER), ORM\GeneratedValue]
    private ?int $id = null;

    #[ORM\Column(type: Types::STRING, length: 16, enumType: SignalFrequency::class)]
    private SignalFrequency $frequency = SignalFrequency::DAILY;

    #[ORM\Column(type: Types::STRING, length: 8, enumType: InboxPriority::class, options: ['default' => 'normal'])]
    private InboxPriority $priority = InboxPriority::NORMAL;

    /**
     * @var Collection<int, User>
     */
    #[ORM\JoinTable(name: 'api_signal_users')]
    #[ORM\JoinColumn(name: 'signal_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'user_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    #[ORM\ManyToMany(targetEntity: User::class)]
    private Collection $users;

    /**
     * @var Collection<int, Group>
     */
    #[ORM\JoinTable(name: 'api_signal_groups')]
    #[ORM\JoinColumn(name: 'signal_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'group_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    #[ORM\ManyToMany(targetEntity: Group::class)]
    private Collection $groups;

    /**
     * @var Collection<int, User>
     */
    #[ORM\JoinTable(name: 'api_signal_subscribers')]
    #[ORM\JoinColumn(name: 'signal_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'user_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    #[ORM\ManyToMany(targetEntity: User::class)]
    private Collection $subscribers;

    /**
     * @var Collection<int, User>
     */
    #[ORM\JoinTable(name: 'api_signal_mutes')]
    #[ORM\JoinColumn(name: 'signal_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'user_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    #[ORM\ManyToMany(targetEntity: User::class)]
    private Collection $mutedUsers;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $nextRunAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastRunAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\OneToOne(targetEntity: View::class),
            ORM\JoinColumn(name: 'view_id', referencedColumnName: 'id', unique: true, nullable: false, onDelete: 'CASCADE')]
        private View $view,
    ) {
        $this->users = new ArrayCollection();
        $this->groups = new ArrayCollection();
        $this->subscribers = new ArrayCollection();
        $this->mutedUsers = new ArrayCollection();
        $this->createdAt = new \DateTimeImmutable();
        // Due at the next scheduled evaluation.
        $this->nextRunAt = $this->createdAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getView(): View
    {
        return $this->view;
    }

    public function getFrequency(): SignalFrequency
    {
        return $this->frequency;
    }

    public function getPriority(): InboxPriority
    {
        return $this->priority;
    }

    /**
     * @return Collection<int, User> targeted users
     */
    public function getUsers(): Collection
    {
        return $this->users;
    }

    /**
     * @return Collection<int, Group> targeted groups
     */
    public function getGroups(): Collection
    {
        return $this->groups;
    }

    /**
     * @return Collection<int, User>
     */
    public function getSubscribers(): Collection
    {
        return $this->subscribers;
    }

    /**
     * @return Collection<int, User>
     */
    public function getMutedUsers(): Collection
    {
        return $this->mutedUsers;
    }

    public function getNextRunAt(): \DateTimeImmutable
    {
        return $this->nextRunAt;
    }

    public function getLastRunAt(): ?\DateTimeImmutable
    {
        return $this->lastRunAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * Targeted users and members of the targeted groups, and subscribers, minus muted users. Not filtered by
     * account state nor rights.
     *
     * @return array<int, User> by id
     */
    public function getRecipients(): array
    {
        $recipients = [];
        foreach ([...$this->users, ...$this->subscribers] as $user) {
            $recipients[(int) $user->getId()] = $user;
        }
        // ponytail: group members are loaded in memory; query them if groups grow to thousands of users.
        foreach ($this->groups as $group) {
            foreach ($group->getUsers() as $user) {
                $recipients[(int) $user->getId()] = $user;
            }
        }
        foreach ($this->mutedUsers as $user) {
            unset($recipients[(int) $user->getId()]);
        }

        return $recipients;
    }

    /**
     * @param list<User>  $users
     * @param list<Group> $groups
     */
    public function define(SignalFrequency $frequency, InboxPriority $priority, array $users, array $groups): void
    {
        if ($frequency !== $this->frequency) {
            $this->nextRunAt = min($this->nextRunAt, $frequency->nextRunAfter($this->lastRunAt ?? $this->createdAt));
        }
        $this->frequency = $frequency;
        $this->priority = $priority;
        $this->users = new ArrayCollection($users);
        $this->groups = new ArrayCollection($groups);
    }

    public function subscribe(User $user): void
    {
        $this->mutedUsers->removeElement($user);
        if (!$this->subscribers->contains($user)) {
            $this->subscribers->add($user);
        }
    }

    public function mute(User $user): void
    {
        $this->subscribers->removeElement($user);
        if (!$this->mutedUsers->contains($user)) {
            $this->mutedUsers->add($user);
        }
    }

    public function ran(\DateTimeImmutable $at): void
    {
        $this->lastRunAt = $at;
        $this->nextRunAt = $this->frequency->nextRunAfter($at);
    }
}
