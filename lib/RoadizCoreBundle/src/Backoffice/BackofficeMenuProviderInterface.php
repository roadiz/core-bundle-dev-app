<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Backoffice;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Contributes entries to the back-office menu described to administration clients
 * (`menu` of `GET /api/admin/context`): the back-office bundle, a third-party bundle or a project.
 *
 * Every entry is returned, whoever reads the menu: the reader removes those whose roles the user does not hold and
 * translates the labels. Among entries sharing a key, the one of the provider with the highest tag priority is kept.
 *
 * @experimental the contract may still change
 */
#[AutoconfigureTag(self::TAG)]
interface BackofficeMenuProviderInterface
{
    public const string TAG = 'roadiz_core.backoffice_menu_provider';

    /**
     * @return iterable<BackofficeMenuEntry>
     */
    public function getMenuEntries(): iterable;
}
