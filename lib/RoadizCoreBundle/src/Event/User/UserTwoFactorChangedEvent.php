<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Event\User;

use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Event\FilterUserEvent;

/**
 * Two-factor authentication was activated or disabled for a user, once the change is flushed.
 * Dispatched by roadiz/two-factor-bundle, if installed.
 */
final class UserTwoFactorChangedEvent extends FilterUserEvent
{
    public function __construct(User $user, private readonly bool $enabled)
    {
        parent::__construct($user);
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }
}
