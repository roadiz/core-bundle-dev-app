<?php

declare(strict_types=1);

namespace App\Tests;

use App\Tests\Helper\DoctrineTrait;
use App\Tests\Helper\SharedBlockTrait;
use Psr\Log\NullLogger;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Cache\CloudflareProxyCache;
use RZ\Roadiz\CoreBundle\Cache\ReverseProxyCache;
use RZ\Roadiz\CoreBundle\Cache\ReverseProxyCacheLocator;
use RZ\Roadiz\CoreBundle\Effect\DeferredEffects;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Event\NodesSources\NodesSourcesUpdatedEvent;
use RZ\Roadiz\CoreBundle\EventSubscriber\CloudflareCacheEventSubscriber;
use RZ\Roadiz\CoreBundle\Message\CachePurgeHttpRequestMessage;
use RZ\Roadiz\CoreBundle\Message\Handler\PurgeReverseProxyCacheMessageHandler;
use RZ\Roadiz\CoreBundle\Message\PurgeReverseProxyCacheMessage;
use RZ\Roadiz\CoreBundle\Node\SharedBlockResolver;
use RZ\Roadiz\CoreBundle\NodeType\Configuration\NodeTypeConfiguration;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodesSourcesRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Cmf\Component\Routing\RouteObjectInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Changing a shared block purges the pages of its placements (dev fixture: AliasBlock declares `sharedBlock`).
 */
final class SharedBlockCachePurgeTest extends KernelTestCase
{
    use DoctrineTrait;
    use SharedBlockTrait;

    #[\Override]
    protected function tearDown(): void
    {
        $this->deleteNodes();

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{array<string, mixed>|string, string|null}>
     */
    public static function declarationProvider(): iterable
    {
        yield 'field alone' => [['field' => 'block'], null];
        yield 'field and container' => [['field' => 'block', 'container' => 'SharedBlocks'], null];
        yield 'no field' => [['container' => 'SharedBlocks'], 'field'];
        yield 'unknown field' => [['field' => 'other'], 'visible "nodes" field'];
        yield 'field of another type' => [['field' => 'text'], 'visible "nodes" field'];
        yield 'hidden field' => [['field' => 'hidden'], 'visible "nodes" field'];
        yield 'unknown key' => [['field' => 'block', 'fields' => 'block'], 'Unrecognized option'];
        yield 'not a map' => ['block', 'sharedBlock'];
    }

    /**
     * @dataProvider declarationProvider
     *
     * @param array<string, mixed>|string $sharedBlock
     */
    public function testDeclaration(array|string $sharedBlock, ?string $error): void
    {
        $process = fn (array $extra) => (new Processor())->processConfiguration(new NodeTypeConfiguration(), ['node_type' => [
            'name' => 'Test',
            'displayName' => 'Test',
            'fields' => [
                ['name' => 'block', 'label' => 'Block', 'type' => 'nodes'],
                ['name' => 'hidden', 'label' => 'Hidden', 'type' => 'nodes', 'visible' => false],
                ['name' => 'text', 'label' => 'Text', 'type' => 'string'],
            ],
            ...$extra,
        ]]);

        self::assertArrayNotHasKey('sharedBlock', $process([]));
        if (null !== $error) {
            $this->expectException(InvalidConfigurationException::class);
            $this->expectExceptionMessage($error);
        }
        self::assertSame($sharedBlock, $process(['sharedBlock' => $sharedBlock])['sharedBlock']);
    }

    public function testDeclarationIsNormalizedLikeTheNamesItRefersTo(): void
    {
        $field = (new NodeTypeField())->setName('blockRef');
        $container = (new NodeType())->setName('shared blocks');
        $nodeType = (new NodeType())->setSharedBlock(['field' => 'blockRef', 'container' => 'shared blocks']);

        self::assertSame(['field' => $field->getName(), 'container' => $container->getName()], $nodeType->getSharedBlock());
        self::assertSame(['field' => 'block'], $nodeType->setSharedBlock(['field' => 'block'])->getSharedBlock());
        self::assertNull($nodeType->setSharedBlock(null)->getSharedBlock());
    }

    public function testPurgesEachPageShowingTheSharedBlockOnce(): void
    {
        // Under a non-reachable root: the shared block has no page of its own.
        $group = $this->node('GroupBlock', $this->node('Menu')->getNode());
        $child = $this->node('BasicBlock', $group->getNode());
        $first = $this->node('Page');
        $second = $this->node('Page');
        $nested = $this->node('Page');
        $this->place($group->getNode(), $first->getNode());
        $this->place($group->getNode(), $first->getNode());
        $this->place($group->getNode(), $this->node('GroupBlock', $second->getNode())->getNode());
        // Placed inside another shared block, itself placed in a page.
        $outer = $this->node('GroupBlock');
        $this->place($group->getNode(), $outer->getNode());
        $this->place($outer->getNode(), $nested->getNode());
        // Not shown: unpublished placement or page, trashed placement, ordinary reference.
        $this->place($group->getNode(), $this->node('Page')->getNode(), NodeStatus::DRAFT);
        $this->place($group->getNode(), $this->node('Page')->getNode(), NodeStatus::DELETED);
        $this->place($group->getNode(), $this->node('Page', status: NodeStatus::DRAFT)->getNode());
        $this->refer($this->node('Page')->getNode(), $group->getNode(), 'node_references');

        $expected = $this->urls([$first, $second, $nested]);
        self::assertSame($expected, $this->purged($group), 'The shared block itself.');
        self::assertSame($expected, $this->purged($child), 'A block inside the shared block.');
    }

    public function testKeepsThePageOfASharedBlockInAPageAndSupportsCycles(): void
    {
        $home = $this->node('Page');
        $other = $this->node('Page');
        $group = $this->node('GroupBlock', $home->getNode());
        $this->place($group->getNode(), $other->getNode());
        $this->place($group->getNode(), $group->getNode());

        self::assertSame($this->urls([$home, $other]), $this->purged($group));
    }

    public function testWithoutDeclarationOnlyThePageOfTheNodeIsPurged(): void
    {
        $page = $this->node('Page');
        $block = $this->node('BasicBlock', $page->getNode());
        $this->place($block->getNode(), $this->node('Page')->getNode());

        $nodeTypes = static::getContainer()->get(NodeTypes::class);
        $nodeTypes->get('AliasBlock')?->setSharedBlock(null);
        static::getContainer()->get(DecoratedNodeTypes::class)->reset();

        self::assertSame([], static::getContainer()->get(SharedBlockResolver::class)->getPlacementFields());
        self::assertSame($this->urls([$page]), $this->purged($block));
    }

    public function testQueriesDoNotGrowWithPlacementsAndTheirNumberIsBounded(): void
    {
        $block = $this->node('BasicBlock');
        $this->place($block->getNode(), $this->node('Page')->getNode());
        $one = $this->countQueries($block, 1);
        foreach (range(1, 4) as $ignored) {
            $this->place($block->getNode(), $this->node('Page')->getNode());
        }

        self::assertGreaterThan(0, $one);
        self::assertSame($one, $this->countQueries($block, 5));
        self::assertNull(static::getContainer()->get(SharedBlockResolver::class)->findPagesShowing(...[...$this->ids($block), 4]));
    }

    public function testClearsTheWholeCacheBeyondTheLimit(): void
    {
        $block = $this->node('BasicBlock');
        $this->place($block->getNode(), $this->node('Page')->getNode());
        $this->place($block->getNode(), $this->node('Page')->getNode());

        self::assertCount(2, $this->purged($block, 2));
        self::assertSame(['http://varnish'], $this->purged($block, 1, 'BAN'));

        $sent = new \ArrayObject();
        $this->cloudflare($sent, 1)->onPurgeRequest(new NodesSourcesUpdatedEvent($block));
        static::getContainer()->get(DeferredEffects::class)->drain();
        self::assertSame(['{"purge_everything":true}'], array_map(fn (CachePurgeHttpRequestMessage $message) => $message->getOptions()['body'], $sent->getArrayCopy()));
    }

    public function testCloudflarePurgesThePagesOnceAfterTheCommit(): void
    {
        $block = $this->node('BasicBlock');
        $page = $this->node('Page');
        $this->place($block->getNode(), $page->getNode());
        $sent = new \ArrayObject();
        $container = static::getContainer();
        $subscriber = $this->cloudflare($sent);

        $container->get(TransactionRunner::class)->run(function () use ($subscriber, $block, $sent): void {
            $subscriber->onPurgeRequest(new NodesSourcesUpdatedEvent($block));
            $subscriber->onPurgeRequest(new NodesSourcesUpdatedEvent($block));
            self::assertCount(0, $sent);
        });

        self::assertCount(1, $sent);
        $body = json_decode((string) $sent[0]->getOptions()['body'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertCount(1, $body['files']);
        self::assertStringEndsWith($this->path($page), $body['files'][0]);
    }

    /**
     * @param \ArrayObject<int, object> $sent
     */
    private function cloudflare(\ArrayObject $sent, int $maxPlacements = SharedBlockResolver::MAX_PLACEMENTS): CloudflareCacheEventSubscriber
    {
        $container = static::getContainer();

        return new CloudflareCacheEventSubscriber(
            $this->bus($sent),
            new ReverseProxyCacheLocator([], new CloudflareProxyCache('cloudflare', 'zone', 'v4', 'bearer', null, null, 3)),
            $container->get(UrlGeneratorInterface::class),
            new NullLogger(),
            $container->get(DeferredEffects::class),
            $container->get(SharedBlockResolver::class),
            $maxPlacements,
        );
    }

    private function countQueries(NodesSources $source, int $expectedPages): int
    {
        $ids = $this->ids($source);
        $this->em()->clear();
        $selects = fn (): int => (int) $this->connection()->fetchAssociative("SHOW SESSION STATUS LIKE 'Com_select'")['Value'];
        $before = $selects();
        self::assertCount($expectedPages, static::getContainer()->get(SharedBlockResolver::class)->findPagesShowing(...$ids) ?? []);

        return $selects() - $before;
    }

    /**
     * @return array{int, TranslationInterface}
     */
    private function ids(NodesSources $source): array
    {
        return [(int) $source->getNode()->getId(), $source->getTranslation()];
    }

    /**
     * @return list<string> URLs purged by the message of the node-source, sorted
     */
    private function purged(NodesSources $source, int $maxPlacements = SharedBlockResolver::MAX_PLACEMENTS, string $method = 'PURGE'): array
    {
        $this->em()->clear();
        $container = static::getContainer();
        $sent = new \ArrayObject();
        $handler = new PurgeReverseProxyCacheMessageHandler(
            $this->bus($sent),
            $container->get(UrlGeneratorInterface::class),
            new ReverseProxyCacheLocator([new ReverseProxyCache('default', 'varnish', 'example.test', 3)]),
            $container->get(AllStatusesNodesSourcesRepository::class),
            $container->get(SharedBlockResolver::class),
            $maxPlacements,
        );
        $handler(new PurgeReverseProxyCacheMessage($source->getId()));
        $urls = [];
        foreach ($sent as $message) {
            self::assertInstanceOf(CachePurgeHttpRequestMessage::class, $message);
            self::assertSame($method, $message->getMethod());
            $urls[] = $message->getUri();
        }
        sort($urls);

        return $urls;
    }

    /**
     * @param list<NodesSources> $pages
     *
     * @return list<string>
     */
    private function urls(array $pages): array
    {
        $urls = array_map(fn (NodesSources $page) => 'http://varnish'.$this->path($page), $pages);
        sort($urls);

        return $urls;
    }

    private function path(NodesSources $page): string
    {
        return static::getContainer()->get(UrlGeneratorInterface::class)->generate(
            RouteObjectInterface::OBJECT_BASED_ROUTE_NAME,
            [RouteObjectInterface::ROUTE_OBJECT => $page],
        );
    }

    /**
     * @param \ArrayObject<int, object> $sent
     */
    private function bus(\ArrayObject $sent): MessageBusInterface
    {
        return new readonly class($sent) implements MessageBusInterface {
            /**
             * @param \ArrayObject<int, object> $sent
             */
            public function __construct(private \ArrayObject $sent)
            {
            }

            #[\Override]
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $envelope = Envelope::wrap($message, $stamps);
                $this->sent[] = $envelope->getMessage();

                return $envelope;
            }
        };
    }
}
