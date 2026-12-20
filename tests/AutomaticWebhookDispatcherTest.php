<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\Core\Handlers\HandlerFactoryInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\Webhook;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Webhook\AutomaticWebhookDispatcher;
use RZ\Roadiz\CoreBundle\Webhook\Exception\TooManyWebhookTriggeredException;
use RZ\Roadiz\CoreBundle\Webhook\WebhookDispatcher;
use RZ\Roadiz\CoreBundle\Webhook\WebhookInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * AutomaticWebhookDispatcher, the entry point for a bundle's own events: every automatic webhook
 * without a subject node, only those whose root node contains it otherwise.
 */
final class AutomaticWebhookDispatcherTest extends KernelTestCase
{
    /** @var list<object> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        foreach (array_reverse($this->created) as $entity) {
            $em->remove($entity);
        }
        $em->flush();

        parent::tearDown();
    }

    public function testDispatchesAutomaticWebhooksForSubjectNode(): void
    {
        $root = $this->createNode();
        $other = $this->createNode();
        $unrestricted = $this->createWebhook(automatic: true);
        $restricted = $this->createWebhook(automatic: true, rootNode: $root);
        $manual = $this->createWebhook(automatic: false);
        $this->em()->flush();
        $ours = [$unrestricted->getId(), $restricted->getId(), $manual->getId()];

        self::assertEqualsCanonicalizing([$unrestricted->getId(), $restricted->getId()], $this->dispatched(null, $ours));
        self::assertEqualsCanonicalizing([$unrestricted->getId(), $restricted->getId()], $this->dispatched($root, $ours));
        self::assertSame([$unrestricted->getId()], $this->dispatched($other, $ours));
    }

    public function testThrottledWebhookIsSkipped(): void
    {
        $this->createWebhook(automatic: true);
        $this->em()->flush();
        $dispatcher = $this->createMock(WebhookDispatcher::class);
        $dispatcher->expects(self::atLeastOnce())->method('dispatch')
            ->willThrowException(new TooManyWebhookTriggeredException(new \DateTimeImmutable('+1 minute')));

        $this->automaticDispatcher($dispatcher)->dispatch();
    }

    /**
     * @param list<string|null> $ours
     *
     * @return list<string|null>
     */
    private function dispatched(?Node $subjectNode, array $ours): array
    {
        $ids = [];
        $dispatcher = $this->createStub(WebhookDispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(function (WebhookInterface $webhook) use (&$ids): void {
            $ids[] = $webhook->getId();
        });
        $this->automaticDispatcher($dispatcher)->dispatch($subjectNode);

        // Ignores the automatic webhooks other tests may have left.
        return array_values(array_intersect($ids, $ours));
    }

    private function automaticDispatcher(WebhookDispatcher $dispatcher): AutomaticWebhookDispatcher
    {
        return new AutomaticWebhookDispatcher(
            $dispatcher,
            static::getContainer()->get(ManagerRegistry::class),
            static::getContainer()->get(HandlerFactoryInterface::class),
        );
    }

    private function createWebhook(bool $automatic, ?Node $rootNode = null): Webhook
    {
        $webhook = (new Webhook())->setAutomatic($automatic)->setRootNode($rootNode);
        $this->em()->persist($webhook);
        $this->created[] = $webhook;

        return $webhook;
    }

    private function createNode(): Node
    {
        $nodeType = static::getContainer()->get(NodeTypes::class)->get('Page');
        self::assertNotNull($nodeType);
        $translation = $this->em()->getRepository(Translation::class)->findDefault();
        self::assertNotNull($translation);
        $node = static::getContainer()->get(UniqueNodeGenerator::class)
            ->generate(nodeType: $nodeType, translation: $translation)
            ->getNode();
        $this->em()->flush();
        $this->created[] = $node;

        return $node;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
