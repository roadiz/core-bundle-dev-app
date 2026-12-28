<?php

declare(strict_types=1);

namespace App\Tests;

use RZ\Roadiz\CoreBundle\Document\DocumentFactory;
use RZ\Roadiz\CoreBundle\Document\PrivateDocumentFactory;
use RZ\Roadiz\Documents\Models\FolderInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Contracts\Service\ResetInterface;

final class DocumentFactoryResetTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{class-string<DocumentFactory|PrivateDocumentFactory>}>
     */
    public static function factoryProvider(): iterable
    {
        yield 'public' => [DocumentFactory::class];
        yield 'private' => [PrivateDocumentFactory::class];
    }

    /**
     * @group legacy
     *
     * @dataProvider factoryProvider
     *
     * @param class-string<DocumentFactory|PrivateDocumentFactory> $class
     */
    public function testServicesResetterClearsFactoryState(string $class): void
    {
        $container = static::getContainer();
        /** @var DocumentFactory|PrivateDocumentFactory $factory */
        $factory = $container->get($class);
        $factory->setFolder($this->createMock(FolderInterface::class))->setFile(new File(__FILE__));

        /** @var ResetInterface $resetter */
        $resetter = $container->get('services_resetter');
        $resetter->reset();

        self::assertNull($factory->getFolder());
        $this->expectException(\BadMethodCallException::class);
        $factory->getFile();
    }
}
