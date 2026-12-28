<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\ApiBundle\Entity\Signal;
use RZ\Roadiz\ApiBundle\Entity\View;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * The signal of a saved view (`/api/admin/views/{id}/signal`), identified by the id of its view. `recipient` and
 * `muted` are the state of the current user; `count` is only set by an evaluation. `users` and `groups` are only
 * shown to whoever may edit the view (null otherwise).
 *
 * @internal
 */
final readonly class AdminSignal implements AdminResourceInterface
{
    /**
     * @param list<int>|null $users
     * @param list<int>|null $groups
     */
    public function __construct(
        private View $view,
        #[Ignore]
        public ?Signal $signal,
        /** Id of the view. */
        public int $id,
        /** `hourly`, `daily` or `weekly`. */
        public ?string $frequency = null,
        /** `low`, `normal` or `high`, copied on the inbox entries it opens. */
        public ?string $priority = null,
        /** Targeted user ids, null unless the current user may edit the view. */
        public ?array $users = null,
        /** Targeted group ids, null unless the current user may edit the view. */
        public ?array $groups = null,
        /** Whether the current user receives the signal (targeted, member of a targeted group, or subscribed, and not muted). */
        public bool $recipient = false,
        /** Whether the current user muted the signal. */
        public bool $muted = false,
        public ?\DateTimeImmutable $lastRunAt = null,
        public ?\DateTimeImmutable $nextRunAt = null,
        public ?\DateTimeImmutable $createdAt = null,
        /** Items of the view for the current user, set by an evaluation only (null when unavailable). */
        public ?int $count = null,
    ) {
    }

    /**
     * @param bool $canEdit   whether the current user may edit the view (ViewVoter::EDIT): only they see the targets
     * @param bool $recipient whether the current user receives the signal (SignalRepository::isReceivedBy())
     */
    public static function fromEntity(View $view, ?Signal $signal, User $user, bool $canEdit, bool $recipient, ?int $count = null): self
    {
        $id = $view->getId() ?? throw new \LogicException('Only persisted views have a signal.');
        if (null === $signal) {
            return new self($view, null, $id);
        }

        return new self(
            $view,
            $signal,
            $id,
            $signal->getFrequency()->value,
            $signal->getPriority()->value,
            $canEdit ? array_values(array_map(fn (User $user) => (int) $user->getId(), $signal->getUsers()->toArray())) : null,
            $canEdit ? array_values(array_map(fn (Group $group) => (int) $group->getId(), $signal->getGroups()->toArray())) : null,
            $recipient,
            $signal->getMutedUsers()->contains($user),
            $signal->getLastRunAt(),
            $signal->getNextRunAt(),
            $signal->getCreatedAt(),
            $count,
        );
    }

    /**
     * The view: the signal is voted on through it (ViewVoter).
     */
    #[\Override]
    #[Ignore]
    public function getEntity(): View
    {
        return $this->view;
    }
}
