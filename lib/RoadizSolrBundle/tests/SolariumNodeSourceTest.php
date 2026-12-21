<?php

declare(strict_types=1);

namespace RZ\Roadiz\SolrBundle\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\Markdown\MarkdownInterface;
use RZ\Roadiz\SolrBundle\ClientRegistryInterface;
use RZ\Roadiz\SolrBundle\Event\NodesSources\NodesSourcesIndexingEvent;
use RZ\Roadiz\SolrBundle\Solarium\SolariumNodeSource;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class SolariumNodeSourceTest extends TestCase
{
    /**
     * TreeWalkerIndexingEventSubscriber gathers blocks fields as sub-resources: indexing
     * listeners must know it, not to walk their own children nor strip their text by realm.
     */
    public function testFieldsAssocTellsListenersWhenGatheredAsSubResource(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            NodesSourcesIndexingEvent::class,
            fn (NodesSourcesIndexingEvent $event) => $event->setAssociations(['sub_resource' => $event->isSubResource()])
        );
        $solarium = new SolariumNodeSource(
            $this->createStub(NodesSources::class),
            $this->createStub(ClientRegistryInterface::class),
            $dispatcher,
            new NullLogger(),
            $this->createStub(MarkdownInterface::class),
        );

        $this->assertSame(['sub_resource' => true], $solarium->getFieldsAssoc(true));
        $this->assertSame(['sub_resource' => false], $solarium->getFieldsAssoc());
    }
}
