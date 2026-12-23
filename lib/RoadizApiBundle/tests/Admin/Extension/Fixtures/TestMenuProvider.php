<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Admin\Extension\Fixtures;

use RZ\Roadiz\CoreBundle\Backoffice\BackofficeMenuEntry;
use RZ\Roadiz\CoreBundle\Backoffice\BackofficeMenuProviderInterface;
use RZ\Roadiz\CoreBundle\Entity\Setting;
use RZ\Roadiz\CoreBundle\Entity\Tag;

/**
 * Menu entries of a third-party bundle, before the ones of Rozier: it replaces its `articles` entry.
 */
final readonly class TestMenuProvider implements BackofficeMenuProviderInterface
{
    #[\Override]
    public function getMenuEntries(): iterable
    {
        yield 'any key' => new BackofficeMenuEntry('test_tags', 'manage.tags', ['ROLE_ACCESS_TAGS', 'ROLE_ACCESS_SETTINGS'], Tag::class, ['search' => 'a'], 'https://events.test/');
        yield 'articles' => new BackofficeMenuEntry('articles', 'Restricted articles', ['ROLE_SUPERADMIN']);
        // Open to everyone, its listing is not.
        yield 'other key' => new BackofficeMenuEntry('test_settings', 'Test settings', listing: Setting::class, filters: ['search' => 'a']);
        yield 'last key' => new BackofficeMenuEntry('test_section', 'Test section', children: [
            new BackofficeMenuEntry('test_unknown', 'Unknown listing', ['ROLE_ACCESS_SETTINGS'], 'Test\Unknown::variant'),
        ]);
    }
}
