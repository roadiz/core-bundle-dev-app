<?php

declare(strict_types=1);

namespace App\Story;

/**
 * Back-office test personas loaded by PersonaStory (anonymous and OpenID
 * personas have no local User entity).
 */
enum Persona: string
{
    case BACKEND_MINIMAL = 'backend_minimal';
    case EDITOR = 'editor';
    case PUBLISHER = 'publisher';
    case DELETER = 'deleter';
    case EDITOR_CHROOTED = 'editor_chrooted';
    case USER_MANAGER = 'user_manager';
    case USER_MANAGER_CHROOTED = 'user_manager_chrooted';
    case ADMIN = 'admin';
    case SUPERADMIN = 'superadmin';

    public function username(): string
    {
        return 'persona_'.$this->value;
    }

    public function isChrooted(): bool
    {
        return self::EDITOR_CHROOTED === $this || self::USER_MANAGER_CHROOTED === $this;
    }
}
