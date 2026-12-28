<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use RZ\Roadiz\CoreBundle\Document\Message\DocumentSvgMessage;
use RZ\Roadiz\CoreBundle\Document\MessageHandler\DocumentSvgMessageHandler;
use RZ\Roadiz\CoreBundle\Entity\Document;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * An SVG whose file cannot be read keeps its stored size, and the failure is reported.
 */
final class DocumentSvgSizeTest extends KernelTestCase
{
    private const string SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 30 20"/>';

    private ?Document $document = null;

    #[\Override]
    protected function tearDown(): void
    {
        $this->storage()->delete($this->document()->getMountPath() ?? '');
        $this->em()->remove($this->document());
        $this->em()->flush();
        $this->document = null;

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string|null, array{int, int}}> stored file content, expected size
     */
    public static function fileProvider(): iterable
    {
        yield 'readable' => [self::SVG, [30, 20]];
        yield 'missing' => [null, [120, 80]];
        yield 'empty' => ['', [120, 80]];
        yield 'not an SVG' => ['<html></html>', [120, 80]];
        yield 'not XML' => ['nothing', [120, 80]];
    }

    /**
     * @dataProvider fileProvider
     *
     * @param array{int, int} $expected
     */
    public function testCommand(?string $content, array $expected): void
    {
        $this->createDocument($content);
        $tester = new CommandTester((new Application(self::bootKernel()))->find('documents:size'));

        $tester->execute([]);

        self::assertSame($expected, $this->storedSize());
        self::assertSame([120, 80] === $expected, str_contains($tester->getDisplay(), 'size-test/'));
    }

    /**
     * @dataProvider fileProvider
     *
     * @param array{int, int} $expected
     */
    public function testHandler(?string $content, array $expected): void
    {
        $this->createDocument($content);

        static::getContainer()->get(DocumentSvgMessageHandler::class)(new DocumentSvgMessage((int) $this->document()->getId()));

        self::assertSame($expected, $this->storedSize());
    }

    private function createDocument(?string $content): void
    {
        $this->document = (new Document())->setFilename('size-'.uniqid().'.svg')->setFolder('size-test')->setMimeType('image/svg+xml');
        $this->document->setImageWidth(120)->setImageHeight(80);
        $this->em()->persist($this->document);
        $this->em()->flush();
        if (null !== $content) {
            $this->storage()->write($this->document->getMountPath() ?? '', $content);
        }
    }

    /**
     * @return array{int, int}
     */
    private function storedSize(): array
    {
        $this->em()->clear();

        return [$this->document()->getImageWidth(), $this->document()->getImageHeight()];
    }

    private function document(): Document
    {
        return $this->em()->find(Document::class, $this->document?->getId()) ?? throw new \LogicException('No document.');
    }

    private function storage(): FilesystemOperator
    {
        return static::getContainer()->get('documents.storage');
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
