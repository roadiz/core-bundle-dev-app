<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Setting;
use RZ\Roadiz\CoreBundle\Enum\FieldType;
use RZ\Roadiz\Documents\UrlGenerators\DocumentUrlGeneratorInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A document URL is built from the options of the request that asks for it, never
 * from options set by a previous request handled by the same kernel (long-running worker).
 */
final class DocumentUrlOptionsIsolationTest extends WebTestCase
{
    private const string CREATED = "\0created";

    private KernelBrowser $client;
    private string $token;

    /** @var array<string, string|null> */
    private array $previousSettings = [];

    /** @var list<int> */
    private array $documents = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->token = substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach ($this->previousSettings as $name => $value) {
            $setting = $em->getRepository(Setting::class)->findOneBy(['name' => $name]);
            if (null === $setting) {
                continue;
            }
            if (self::CREATED === $value) {
                $em->remove($setting);
            } else {
                $setting->setValue($value);
            }
        }
        foreach ($this->documents as $id) {
            $document = $em->find(Document::class, $id);
            if (null !== $document) {
                $em->remove($document);
            }
        }
        $em->flush();

        parent::tearDown();
    }

    public function testAdminLogoUrlNeverUsesOptionsLeftOnTheGenerator(): void
    {
        $this->setDocumentSetting('admin_image', $this->createImage('logo'));
        $this->em()->clear();

        // Options left on the shared URL generator by another caller.
        static::getContainer()->get(DocumentUrlGeneratorInterface::class)->setOptions(['width' => 1920]);

        $crawler = $this->client->request('GET', '/rz-admin/login');
        self::assertResponseIsSuccessful();
        $logoUrl = (string) $crawler->filter('link[rel="icon"][href*="logo_'.$this->token.'"]')->attr('href');

        self::assertStringContainsString('logo_'.$this->token, $logoUrl);
        self::assertStringNotContainsString('w1920', $logoUrl, 'The logo URL does not reuse the options of the previous request.');
    }

    public function testServicesResetterClearsUrlGeneratorOptions(): void
    {
        $container = static::getContainer();
        $generator = $container->get(DocumentUrlGeneratorInterface::class);
        $image = $this->createImage('direct');

        $generator->setOptions(['width' => 1920]);
        $container->get('services_resetter')->reset();

        $url = $generator->setDocument($image)->getUrl();
        self::assertStringNotContainsString('w1920', $url, 'Options never outlive the request that set them.');
    }

    private function createImage(string $name): Document
    {
        $document = new Document();
        $document->setFolder($this->token);
        $document->setFilename($name.'-'.$this->token.'.jpg');
        $document->setMimeType('image/jpeg');
        $this->em()->persist($document);
        $this->em()->flush();
        $this->documents[] = (int) $document->getId();

        return $document;
    }

    private function setDocumentSetting(string $name, Document $document): void
    {
        $setting = $this->em()->getRepository(Setting::class)->findOneBy(['name' => $name]);
        if (null === $setting) {
            $setting = new Setting();
            $setting->setName($name);
            $setting->setType(FieldType::DOCUMENTS_T);
            $this->em()->persist($setting);
            $this->previousSettings[$name] = self::CREATED;
        } else {
            $this->previousSettings[$name] = $setting->getRawValue();
        }
        $setting->setValue((string) $document->getId());
        $this->em()->flush();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
