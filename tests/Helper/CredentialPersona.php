<?php

declare(strict_types=1);

namespace App\Tests\Helper;

/**
 * Credential personas of the `editor` persona (PersonaClientTrait::credential()): personal
 * tokens in a given state, and JWTs that the `api_admin` firewall must refuse.
 */
enum CredentialPersona: string
{
    case TOKEN_READONLY = 'token_readonly';
    case TOKEN_REVOKED = 'token_revoked';
    case TOKEN_EXPIRED = 'token_expired';
    case PREVIEW_JWT = 'preview_jwt';
    case LOGIN_LINK_JWT = 'login_link_jwt';
    case FULL_JWT = 'full_jwt';
}
