<?php

declare(strict_types=1);

namespace RZ\Roadiz\Documents\Tests\Events;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use League\Flysystem\MountManager;
use PHPUnit\Framework\TestCase;
use RZ\Roadiz\Documents\Events\DocumentLifeCycleSubscriber;
use RZ\Roadiz\Documents\Models\SimpleDocument;

final class DocumentLifeCycleSubscriberTest extends TestCase
{
    public function testReplacedFileIsDeletedFromItsPreviousFolder(): void
    {
        $document = (new SimpleDocument())->setFolder('new')->setFilename('b.jpg');
        $storage = $this->createMock(MountManager::class);
        $storage->method('fileExists')->willReturnCallback(fn (string $path): bool => 'public://old/a.jpg' === $path);
        $storage->expects($this->once())->method('delete')->with('public://old/a.jpg');
        $storage->expects($this->never())->method('move');

        $changeSet = ['folder' => ['old', 'new'], 'filename' => ['a.jpg', 'b.jpg']];
        (new DocumentLifeCycleSubscriber($storage))->preUpdate(
            new PreUpdateEventArgs($document, $this->createMock(EntityManagerInterface::class), $changeSet)
        );
    }
}
