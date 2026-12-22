<?php

declare(strict_types=1);

namespace App\Tests;

use RZ\Roadiz\CoreBundle\Document\DocumentFactory;
use RZ\Roadiz\CoreBundle\Document\PrivateDocumentFactory;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\Documents\AbstractDocumentFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\File\File;

/**
 * Document factories never keep the file and folder set by a request or message once the next one is handled by the
 * same kernel (Messenger worker).
 */
final class DocumentFactoryResetTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{class-string<AbstractDocumentFactory>}>
     */
    public static function documentFactoryProvider(): iterable
    {
        yield 'public' => [DocumentFactory::class];
        yield 'private' => [PrivateDocumentFactory::class];
    }

    /**
     * @dataProvider documentFactoryProvider
     *
     * @param class-string<AbstractDocumentFactory> $class
     */
    public function testDocumentIsNotStoredInTheFolderOfAPreviousMessage(string $class): void
    {
        $factory = self::getContainer()->get($class);
        $folder = (new Folder())->setFolderName('previous');
        $factory->setFolder($folder)->setFile($this->file());

        self::getContainer()->get('services_resetter')->reset();

        self::assertNull($factory->getFolder());
        $document = $factory->setFile($this->file())->getDocument(false, true);
        self::assertInstanceOf(Document::class, $document);
        // Never flushed: only its file remains.
        self::getContainer()->get('roadiz_core.flysystem.mount_manager')->delete((string) $document->getMountPath());
        self::assertCount(0, $document->getFolders());
        self::assertCount(0, $folder->getDocuments());

        self::getContainer()->get('services_resetter')->reset();
        $this->expectException(\BadMethodCallException::class);
        $factory->getFile();
    }

    private function file(): File
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'factory_reset_').'.txt';
        file_put_contents($path, uniqid());

        return new File($path);
    }
}
