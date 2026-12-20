<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Translation;

/**
 * A translations handler backed by an application service (a Core `*Manager` or `*Updater`) that votes, flushes and
 * logs its writes itself: AdminTranslationsProcessor then neither flushes nor logs them, so a write is logged once.
 * It still checks the locale, runs `dryRun` and answers.
 *
 * - upsert() with $dryRun only checks (the service `check*Translation()`, its violations thrown as a
 *   ValidationFailedException), otherwise writes through the service;
 * - delete() writes through the service.
 *
 * @experimental as AdminTranslationsHandlerInterface
 */
interface AdminServiceTranslationsHandlerInterface extends AdminTranslationsHandlerInterface
{
}
