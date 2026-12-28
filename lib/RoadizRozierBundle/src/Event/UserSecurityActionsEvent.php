<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Event;

use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Allows other bundles to add actions to the security page of a user. Dispatched once its security change is
 * granted (UserVoter::EDIT_SECURITY): listeners still vote what their own action requires.
 */
final class UserSecurityActionsEvent extends Event
{
    /**
     * @var list<array{label: string, path: string, icon: string}>
     */
    private array $actions = [];

    public function __construct(public readonly User $user)
    {
    }

    public function addAction(string $label, string $path, string $icon): void
    {
        $this->actions[] = [
            'label' => $label,
            'path' => $path,
            'icon' => $icon,
        ];
    }

    /**
     * @return list<array{label: string, path: string, icon: string}>
     */
    public function getActions(): array
    {
        return $this->actions;
    }
}
