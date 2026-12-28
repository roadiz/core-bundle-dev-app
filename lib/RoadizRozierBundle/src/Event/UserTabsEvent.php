<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Event;

use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Allows other bundles to add tabs to the pages of a user (`users/navBar.html.twig`). Listeners vote what their own
 * page requires.
 */
final class UserTabsEvent extends Event
{
    /**
     * @var array<string, array{label: string, path: string}>
     */
    private array $tabs = [];

    public function __construct(public readonly User $user)
    {
    }

    /**
     * @param string $name given as `current` by the page of the tab, to show it active
     */
    public function addTab(string $name, string $label, string $path): void
    {
        $this->tabs[$name] = ['label' => $label, 'path' => $path];
    }

    /**
     * @return array<string, array{label: string, path: string}>
     */
    public function getTabs(): array
    {
        return $this->tabs;
    }
}
