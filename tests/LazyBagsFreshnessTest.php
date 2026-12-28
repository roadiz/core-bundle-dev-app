<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Bag\Settings;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeDecorator;
use RZ\Roadiz\CoreBundle\Entity\Setting;
use RZ\Roadiz\CoreBundle\Enum\NodeTypeDecoratorProperty;
use RZ\Roadiz\CoreBundle\NodeType\NodeTypeDecoratorInput;
use RZ\Roadiz\CoreBundle\NodeType\NodeTypeDecoratorManager;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Settings and node-type decorators read by a request reflect the database at that request,
 * even when another process (worker) changed them after a previous request of the same kernel.
 */
final class LazyBagsFreshnessTest extends KernelTestCase
{
    private ?int $settingId = null;
    private ?int $decoratorId = null;

    #[\Override]
    protected function tearDown(): void
    {
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        if (null !== $this->settingId) {
            $connection->delete('settings', ['id' => $this->settingId]);
        }
        if (null !== $this->decoratorId) {
            $connection->delete('node_type_decorators', ['id' => $this->decoratorId]);
        }

        parent::tearDown();
    }

    public function testSettingChangedByAnotherWorkerIsReadAfterReset(): void
    {
        $container = static::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $name = 'worker_freshness_'.bin2hex(random_bytes(4));
        $setting = new Setting();
        $setting->setName($name);
        $setting->setValue('Before');
        $em->persist($setting);
        $em->flush();
        $this->settingId = (int) $setting->getId();
        $name = (string) $setting->getName();

        $settings = $container->get(Settings::class);
        self::assertSame('Before', $settings->get($name));

        // Another worker saves the setting.
        $em->getConnection()->update('settings', ['value' => 'Changed elsewhere'], ['id' => $this->settingId]);
        $container->get('services_resetter')->reset();

        self::assertSame('Changed elsewhere', $settings->get($name), 'A new request reads current settings.');
    }

    public function testNodeTypeDecoratorAddedByAnotherWorkerIsReadAfterReset(): void
    {
        $decorated = $this->addDecoratorElsewhere();
        static::getContainer()->get('services_resetter')->reset();

        self::assertSame('Decorated elsewhere', $decorated->get('Page')?->getDisplayName(), 'A new request reads current decorators.');
    }

    /**
     * Decorators of every node-type are read in a single query, not one per node-type.
     */
    public function testNodeTypeDecoratorsAreReadInOneQuery(): void
    {
        $decorated = $this->addDecoratorElsewhere();
        static::getContainer()->get('services_resetter')->reset();
        self::assertGreaterThan(1, \count(static::getContainer()->get(NodeTypes::class)->all()));

        // SHOW STATUS may count itself as a SELECT (MySQL): measure it.
        $first = $this->selectCount();
        $before = $this->selectCount();
        $overhead = $before - $first;
        self::assertSame('Decorated elsewhere', $decorated->get('Page')?->getDisplayName());
        self::assertSame(1, $this->selectCount() - $before - $overhead);
    }

    /**
     * A decorator written by NodeTypeDecoratorManager is read by the rest of the same request, inside its transaction
     * too (a batch), and no more once it is rolled back.
     */
    public function testNodeTypeDecoratorWrittenByTheManagerIsReadByTheSameRequest(): void
    {
        $container = static::getContainer();
        $decorated = $container->get(DecoratedNodeTypes::class);
        $manager = $container->get(NodeTypeDecoratorManager::class);
        $original = $decorated->get('Page')?->getDisplayName();
        $input = new NodeTypeDecoratorInput('Page.', NodeTypeDecoratorProperty::NODE_TYPE_DISPLAY_NAME, 'Decorated here');

        try {
            $container->get(TransactionRunner::class)->run(function () use ($manager, $input, $decorated): void {
                $manager->create(Actor::system(), $input);
                self::assertSame('Decorated here', $decorated->get('Page')?->getDisplayName(), 'Read inside the transaction.');

                throw new \RuntimeException('Rolled back.');
            });
        } catch (\RuntimeException) {
        }
        static::getContainer()->get('doctrine')->resetManager();
        self::assertSame($original, $decorated->get('Page')?->getDisplayName(), 'Forgotten once rolled back.');

        $decorator = $manager->create(Actor::system(), $input);
        $this->decoratorId = (int) $decorator->getId();
        self::assertSame('Decorated here', $decorated->get('Page')?->getDisplayName());
        $manager->update(Actor::system(), $decorator, new NodeTypeDecoratorInput('Page.', NodeTypeDecoratorProperty::NODE_TYPE_DISPLAY_NAME, 'Changed here'));
        self::assertSame('Changed here', $decorated->get('Page')?->getDisplayName());
        $manager->delete(Actor::system(), $decorator);
        self::assertSame($original, $decorated->get('Page')?->getDisplayName());
    }

    private function selectCount(): int
    {
        $row = static::getContainer()->get(EntityManagerInterface::class)->getConnection()
            ->fetchAssociative("SHOW SESSION STATUS LIKE 'Com_select'");

        return (int) ($row['Value'] ?? $row['VALUE'] ?? 0);
    }

    private function addDecoratorElsewhere(): DecoratedNodeTypes
    {
        $container = static::getContainer();
        $decorated = $container->get(DecoratedNodeTypes::class);
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        self::assertNotNull($nodeType);
        self::assertNotSame('Decorated elsewhere', $decorated->get('Page')?->getDisplayName());

        // Another worker saves a decorator.
        $em = $container->get(EntityManagerInterface::class);
        $decorator = NodeTypeDecorator::withNodeType($nodeType, null, NodeTypeDecoratorProperty::NODE_TYPE_DISPLAY_NAME, 'Decorated elsewhere');
        $em->persist($decorator);
        $em->flush();
        $this->decoratorId = (int) $decorator->getId();

        return $decorated;
    }
}
