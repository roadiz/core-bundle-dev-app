<?php

declare(strict_types=1);

namespace App\Tests;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\RozierBundle\DependencyInjection\Configuration;
use Symfony\Component\Config\Definition\Processor;

final class RozierMenuConfigurationTest extends TestCase
{
    public function testEntriesNameTheirListing(): void
    {
        $filters = ['nodeType' => ['Article'], 'fields.some-field' => ['eq' => 'a']];
        $entry = ['name' => 'articles', 'icon' => 'uk-icon', 'listing' => Node::class, 'filters' => $filters];

        $config = (new Processor())->processConfiguration(new Configuration(), [[
            'entries' => [
                'articles' => [...$entry, 'subentries' => ['drafts' => $entry]],
                'plain' => ['name' => 'plain', 'icon' => 'uk-icon'],
            ],
        ]]);

        foreach ([$config['entries']['articles'], $config['entries']['articles']['subentries']['drafts']] as $processed) {
            self::assertSame(Node::class, $processed['listing']);
            self::assertSame($filters, $processed['filters']);
        }
        self::assertNull($config['entries']['plain']['listing']);
        self::assertSame([], $config['entries']['plain']['filters']);
    }
}
