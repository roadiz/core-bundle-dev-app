<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Token;

/**
 * How a personal API token was issued.
 */
enum ApiTokenOrigin: string
{
    case PASSWORD = 'password';
    case BROWSER = 'browser';
    case WEB = 'web';
    case BACKOFFICE = 'backoffice';
    case CONSOLE = 'console';
}
