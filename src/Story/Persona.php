<?php

declare(strict_types=1);

namespace App\Story;

/**
 * Test personas loaded by PersonaStory (anonymous and OpenID personas have no
 * local User entity). All are back-office users except `public_user`.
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
    /** Front-office account (ROLE_PUBLIC_USER only, as created by /api/users/signup). */
    case PUBLIC_USER = 'public_user';
    /** `editor` with TOTP two-factor authentication enabled. */
    case USER_2FA = 'user_2fa';
    /** `editor` whose account is disabled. */
    case USER_DISABLED = 'user_disabled';
    /** `editor` whose account has expired. */
    case USER_EXPIRED = 'user_expired';
    /** `editor` whose credentials have expired. */
    case CREDENTIALS_EXPIRED = 'credentials_expired';

    public function username(): string
    {
        return 'persona_'.$this->value;
    }

    public function isChrooted(): bool
    {
        return self::EDITOR_CHROOTED === $this || self::USER_MANAGER_CHROOTED === $this;
    }
}
