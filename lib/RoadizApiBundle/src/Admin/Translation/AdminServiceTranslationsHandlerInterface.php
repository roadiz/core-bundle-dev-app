<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Translation;

use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * A translations handler backed by an application service (a Core `*Manager` or `*Updater`) that votes, flushes and
 * logs its writes itself: AdminTranslationsProcessor then neither flushes nor logs them, so a write is logged once.
 * It still checks the locale, runs `dryRun` and answers.
 *
 * - check() answers the dry run of a PATCH: the service `check*Translation()` result, whose changes and warnings
 *   (side effects included) are reported as they are, and whose violations are a 422;
 * - upsert() writes through the service (AdminTranslationsProcessor never calls it with $dryRun);
 * - delete() writes through the service.
 *
 * @experimental as AdminTranslationsHandlerInterface
 */
interface AdminServiceTranslationsHandlerInterface extends AdminTranslationsHandlerInterface
{
    /**
     * Checks the merge-patch of the translation in an available locale, as upsert() would apply it. Never writes.
     *
     * @param array<string, mixed> $patch
     *
     * @throws ValidationFailedException for values the service input does not accept (422)
     */
    public function check(object $subject, string $locale, array $patch): CheckResult;
}
