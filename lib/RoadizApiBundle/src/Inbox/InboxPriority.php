<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Inbox;

/**
 * Priority of an inbox entry, copied from its source when the entry is opened.
 */
enum InboxPriority: string
{
    case LOW = 'low';
    case NORMAL = 'normal';
    case HIGH = 'high';
}
