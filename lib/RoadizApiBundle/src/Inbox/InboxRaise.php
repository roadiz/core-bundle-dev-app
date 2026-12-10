<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Inbox;

/**
 * Outcome of InboxManager::raise(). Only CREATED starts a new episode: a producer notifies
 * its recipients on CREATED only.
 */
enum InboxRaise: string
{
    /** No open entry: a new one was opened. */
    case CREATED = 'created';
    /** An entry resolved within the reopen window was opened again. */
    case REOPENED = 'reopened';
    /** The entry was already open: its count was updated. */
    case UPDATED = 'updated';
}
