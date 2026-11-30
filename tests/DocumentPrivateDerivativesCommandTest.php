<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use RZ\Roadiz\Core\AbstractEntities\AbstractField;
use RZ\Roadiz\CoreBundle\Entity\Attribute;
use RZ\Roadiz\CoreBundle\Entity\AttributeDocuments;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Setting;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Documents created before private derivatives were enforced: public thumbnails and raw
 * copies of private documents. Public documents linked to answers, and derivatives also used
 * elsewhere, are only listed: changing them would lose data or break public pages.
 */
final class DocumentPrivateDerivativesCommandTest extends KernelTestCase
{
    /** @var list<string> */
    private array $folders = [];
    /** @var list<array{class-string, int}> */
    private array $created = [];

    protected function tearDown(): void
    {
        static::getContainer()->get('doctrine')->resetManager();
        $em = $this->em();
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }
        foreach ($this->folders as $folder) {
            foreach (['public://', 'private://'] as $mount) {
                if ($this->storage()->directoryExists($mount.$folder)) {
                    $this->storage()->deleteDirectory($mount.$folder);
                }
            }
        }

        parent::tearDown();
    }

    public function testCommandFixesLegacyDataAndIsIdempotent(): void
    {
        $state = $this->createLegacyState();

        $tester = $this->runCommand();
        $tester->assertCommandIsSuccessful();
        $this->assertFixedState($state);

        $tester = $this->runCommand();
        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('0 document(s) made private', $tester->getDisplay());
        self::assertStringContainsString('4 document(s) left public to review', $tester->getDisplay());
        $this->assertFixedState($state);
    }

    public function testDryRunListsChangesWithoutApplyingThem(): void
    {
        $state = $this->createLegacyState();

        $tester = $this->runCommand(['--dry-run' => true]);
        $tester->assertCommandIsSuccessful();

        $display = $tester->getDisplay();
        foreach (['thumbnail', 'thumbnailRaw', 'raw'] as $key) {
            self::assertStringContainsString($state[$key]->getRelativePath() ?? '', $display);
        }
        self::assertStringContainsString('linked to custom form answer', $display);
        self::assertStringContainsString('used elsewhere', $display);
        self::assertStringNotContainsString($state['publicThumbnail']->getRelativePath() ?? '', $display);

        $this->em()->clear();
        foreach (['thumbnail', 'thumbnailRaw', 'raw', 'linkedPublic', 'publicThumbnail', 'sharedThumbnail', 'sharedRawThumbnail', 'sharedRaw', 'settingThumbnail'] as $key) {
            $document = $this->reload($state[$key]);
            self::assertFalse($document->isPrivate(), $key);
            self::assertTrue($this->storage()->fileExists('public://'.$document->getRelativePath()), $key);
        }
        self::assertCount(1, $this->reload($state['linkedPublic'])->getCustomFormFieldAttributes());
    }

    /**
     * @param array<string, Document> $state
     */
    private function assertFixedState(array $state): void
    {
        $this->em()->clear();

        // Derivatives of private documents, transitively, are private and moved to private storage.
        foreach (['thumbnail', 'thumbnailRaw', 'raw'] as $key) {
            $document = $this->reload($state[$key]);
            self::assertTrue($document->isPrivate(), $key);
            self::assertTrue($this->storage()->fileExists('private://'.$document->getRelativePath()), $key);
            self::assertFalse($this->storage()->fileExists('public://'.$document->getRelativePath()), $key);
        }

        // Public document linked to an answer, and derivative used elsewhere: untouched.
        $linkedPublic = $this->reload($state['linkedPublic']);
        self::assertFalse($linkedPublic->isPrivate());
        self::assertCount(1, $linkedPublic->getCustomFormFieldAttributes());
        self::assertTrue($this->storage()->fileExists('public://'.$linkedPublic->getRelativePath()));
        foreach (['sharedThumbnail', 'sharedRawThumbnail', 'sharedRaw', 'settingThumbnail'] as $key) {
            $document = $this->reload($state[$key]);
            self::assertFalse($document->isPrivate(), $key);
            self::assertTrue($this->storage()->fileExists('public://'.$document->getRelativePath()), $key);
        }

        // Private attachment stays attached, derivative of a public document stays public.
        self::assertCount(1, $this->reload($state['attachment'])->getCustomFormFieldAttributes());
        $publicThumbnail = $this->reload($state['publicThumbnail']);
        self::assertFalse($publicThumbnail->isPrivate());
        self::assertTrue($this->storage()->fileExists('public://'.$publicThumbnail->getRelativePath()));
    }

    /**
     * @return array<string, Document>
     */
    private function createLegacyState(): array
    {
        // Private custom form attachment with a public thumbnail, itself downscaled from a public raw.
        $attachment = $this->createDocument(true, 'answer.pdf');
        $this->attachToAnswer($attachment);
        $thumbnail = $this->createDocument(false, 'answer.png');
        $thumbnail->setOriginal($attachment);
        $thumbnailRaw = $this->createDocument(false, 'answer-raw.png');
        $thumbnailRaw->setRaw(true);
        $thumbnail->setRawDocument($thumbnailRaw);

        // Ordinary private image with a public raw copy.
        $private = $this->createDocument(true, 'private.jpg');
        $raw = $this->createDocument(false, 'private-raw.jpg');
        $raw->setRaw(true);
        $private->setRawDocument($raw);

        // Public document linked to an answer by the old deduplication.
        $linkedPublic = $this->createDocument(false, 'shared.pdf');
        $this->attachToAnswer($linkedPublic);

        // Public image used by an attribute and chosen as thumbnail of a private document.
        $privatePdf = $this->createDocument(true, 'members.pdf');
        $sharedThumbnail = $this->createDocument(false, 'shared.png');
        $sharedThumbnail->setOriginal($privatePdf);
        $attribute = new Attribute();
        $attribute->setCode('private-derivatives-'.uniqid());
        $this->em()->persist($attribute);
        $this->em()->persist(new AttributeDocuments($attribute, $sharedThumbnail));
        $this->em()->flush();
        $this->created[] = [Attribute::class, (int) $attribute->getId()];

        // Unused thumbnail of a private document whose raw copy is used by an attribute:
        // making the thumbnail private would also make its raw copy private.
        $privateVideo = $this->createDocument(true, 'members.mp4');
        $sharedRawThumbnail = $this->createDocument(false, 'members.jpg');
        $sharedRawThumbnail->setOriginal($privateVideo);
        $sharedRaw = $this->createDocument(false, 'members-raw.jpg');
        $sharedRaw->setRaw(true);
        $sharedRawThumbnail->setRawDocument($sharedRaw);
        $rawAttribute = new Attribute();
        $rawAttribute->setCode('private-derivatives-raw-'.uniqid());
        $this->em()->persist($rawAttribute);
        $this->em()->persist(new AttributeDocuments($rawAttribute, $sharedRaw));
        $this->em()->flush();
        $this->created[] = [Attribute::class, (int) $rawAttribute->getId()];

        // Public image used by a setting (site logo) and chosen as thumbnail of a private document.
        $privateDocument = $this->createDocument(true, 'members-report.pdf');
        $settingThumbnail = $this->createDocument(false, 'logo.png');
        $settingThumbnail->setOriginal($privateDocument);
        $setting = new Setting();
        $setting->setName('private_derivatives_'.uniqid());
        $setting->setType(AbstractField::DOCUMENTS_T);
        $setting->setValue($settingThumbnail->getId());
        $this->em()->persist($setting);
        $this->em()->flush();
        $this->created[] = [Setting::class, (int) $setting->getId()];

        // Public document with a public thumbnail: untouched.
        $publicOriginal = $this->createDocument(false, 'public.pdf');
        $publicThumbnail = $this->createDocument(false, 'public.png');
        $publicThumbnail->setOriginal($publicOriginal);

        $this->em()->flush();

        return [
            'attachment' => $attachment,
            'thumbnail' => $thumbnail,
            'thumbnailRaw' => $thumbnailRaw,
            'raw' => $raw,
            'linkedPublic' => $linkedPublic,
            'publicThumbnail' => $publicThumbnail,
            'sharedThumbnail' => $sharedThumbnail,
            'sharedRawThumbnail' => $sharedRawThumbnail,
            'sharedRaw' => $sharedRaw,
            'settingThumbnail' => $settingThumbnail,
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    private function runCommand(array $input = []): CommandTester
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('documents:privatize:derivatives'));
        $tester->execute($input, ['interactive' => false]);

        return $tester;
    }

    private function createDocument(bool $private, string $filename): Document
    {
        $storageFolder = hash('crc32b', uniqid('private_derivatives_', true));
        $this->folders[] = $storageFolder;

        $document = new Document();
        $document->setFolder($storageFolder);
        $document->setFilename($filename);
        $this->storage()->write(($private ? 'private://' : 'public://').$document->getRelativePath(), uniqid());
        $document->setMimeType('application/octet-stream');
        $document->setPrivate($private);
        $this->em()->persist($document);
        $this->em()->flush();
        $this->created[] = [Document::class, (int) $document->getId()];

        return $document;
    }

    private function attachToAnswer(Document $document): void
    {
        $customForm = new CustomForm();
        $customForm->setName('private-derivatives-'.uniqid());
        $customForm->setDisplayName($customForm->getName());
        $this->em()->persist($customForm);

        $field = new CustomFormField();
        $field->setCustomForm($customForm);
        $field->setName('file');
        $field->setLabel('File');
        $field->setType(AbstractField::DOCUMENTS_T);
        $customForm->addField($field);
        $this->em()->persist($field);

        $answer = new CustomFormAnswer();
        $answer->setCustomForm($customForm);
        $answer->setIp('127.0.0.1');
        $answer->setSubmittedAt(new \DateTime());
        $this->em()->persist($answer);

        $attribute = new CustomFormFieldAttribute();
        $attribute->setCustomFormAnswer($answer);
        $attribute->setCustomFormField($field);
        $attribute->getDocuments()->add($document);
        $this->em()->persist($attribute);
        $this->em()->flush();
        // Custom form removal cascades to its answers and their attributes.
        $this->created[] = [CustomForm::class, (int) $customForm->getId()];
    }

    private function reload(Document $document): Document
    {
        $reloaded = $this->em()->find(Document::class, $document->getId());
        self::assertInstanceOf(Document::class, $reloaded);

        return $reloaded;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function storage(): FilesystemOperator
    {
        return static::getContainer()->get('documents.storage');
    }
}
