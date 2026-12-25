<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\Persistence\ManagerRegistry;
use Monolog\Level;
use Monolog\LogRecord;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Document\DocumentFactory;
use RZ\Roadiz\CoreBundle\Document\MediaFinder\UnsplashPictureFinder;
use RZ\Roadiz\CoreBundle\Document\PrivateDocumentFactory;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\EntityApi\NodeSourceApi;
use RZ\Roadiz\CoreBundle\Logger\DoctrineHandler;
use RZ\Roadiz\CoreBundle\Logger\Entity\Log;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Preview\PreviewResolverInterface;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Translation\TranslationViewer;
use RZ\Roadiz\Documents\AbstractDocumentFactory;
use RZ\Roadiz\Documents\UrlGenerators\DocumentUrlGeneratorInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Shared services never keep the state set by a request once the next one is handled by the same kernel
 * (long-running worker).
 */
final class WorkerStateResetTest extends WebTestCase
{
    private KernelBrowser $client;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        while ($em->getConnection()->isTransactionActive()) {
            $em->getConnection()->rollBack();
        }
        $em->clear();
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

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
    public function testDocumentIsNotStoredInTheFolderOfAPreviousRequest(string $class): void
    {
        $factory = static::getContainer()->get($class);
        $folder = (new Folder())->setFolderName('previous');
        $factory->setFolder($folder)->setFile($this->file());

        $this->endRequest();

        self::assertNull($factory->getFolder());
        $document = $factory->setFile($this->file())->getDocument(false, true);
        self::assertInstanceOf(Document::class, $document);
        // Never flushed: only its file remains.
        static::getContainer()->get('roadiz_core.flysystem.mount_manager')->delete((string) $document->getMountPath());
        self::assertCount(0, $document->getFolders());
        self::assertCount(0, $folder->getDocuments());

        $this->endRequest();

        // As an embed without thumbnail does.
        $document = $factory->getDocument(true, true);
        self::assertInstanceOf(Document::class, $document);
        self::assertSame('', (string) $document->getFilename(), 'The file of a previous request is not used.');
    }

    public function testRandomPictureOfAPreviousRequestIsNotReused(): void
    {
        $id = 0;
        $finder = new UnsplashPictureFinder(new MockHttpClient(function () use (&$id): JsonMockResponse {
            return new JsonMockResponse(['id' => 'picture-'.++$id, 'urls' => ['full' => 'https://images.test/'.$id]]);
        }), 'client-id');

        self::assertSame('https://images.test/1', $finder->getThumbnailURL());
        self::assertSame('picture-1', $finder->getEmbedId());

        $finder->reset();
        self::assertSame('', $finder->getEmbedId());
        self::assertSame('https://images.test/2', $finder->getThumbnailURL());
        self::assertTrue($this->isReset(UnsplashPictureFinder::class));
    }

    public function testTranslationViewerForgetsTheTranslation(): void
    {
        // Autoconfigured, but only kept in the container of the projects using it.
        self::assertInstanceOf(ResetInterface::class, $viewer = new TranslationViewer(
            static::getContainer()->get(ManagerRegistry::class),
            static::getContainer()->get(RouterInterface::class),
            static::getContainer()->get(PreviewResolverInterface::class),
            false,
        ));
        $viewer->setTranslation((new Translation())->setLocale('fr'));

        $viewer->reset();

        self::assertNull($viewer->getTranslation());
    }

    public function testNodeSourceApiForgetsTheNodeType(): void
    {
        $api = static::getContainer()->get(NodeSourceApi::class);
        $default = $api->getRepository()->getClassName();
        $api->getOneBy(['node.nodeType' => static::getContainer()->get(NodeTypes::class)->get('Page')]);
        self::assertNotSame($default, $api->getRepository()->getClassName());

        $this->endRequest();

        self::assertSame($default, $api->getRepository()->getClassName());
    }

    /**
     * The entity manager dedicated to the logs is closed by a failed insertion.
     */
    public function testLogsAreWrittenAfterAFailedInsertion(): void
    {
        $registry = static::getContainer()->get(ManagerRegistry::class);
        $handler = new DoctrineHandler(
            $registry,
            static::getContainer()->get(TokenStorageInterface::class),
            static::getContainer()->get(RequestStack::class),
            static::getContainer()->get(DocumentUrlGeneratorInterface::class),
        );
        $manager = $registry->getManagerForClass(Log::class);
        self::assertInstanceOf(EntityManagerInterface::class, $manager);
        self::assertNotSame($registry->getManager(), $manager);
        $message = 'worker-state-'.uniqid();

        $manager->close();
        $handler->handle(new LogRecord(new \DateTimeImmutable(), 'app', Level::Info, $message));

        $log = $registry->getRepository(Log::class)->findOneBy(['message' => $message]);
        self::assertInstanceOf(Log::class, $log);
        $registry->getConnection()->executeStatement('DELETE FROM log WHERE message = ?', [$message]);
    }

    /**
     * Everything the next requests write would otherwise be lost with the transaction.
     */
    public function testAFailedTranstypeLeavesNoOpenTransaction(): void
    {
        $container = static::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);
        $source = $container->get(UniqueNodeGenerator::class)->generate(nodeType: $nodeType, translation: $translation);
        $this->em()->flush();
        $nodeId = (int) $source->getNode()->getId();
        $this->created[] = [Node::class, $nodeId];
        $this->login();

        $crawler = $this->client->request('GET', '/rz-admin/nodes/edit/'.$nodeId.'/transtype');
        self::assertResponseIsSuccessful();
        $field = $crawler->filter('[name$="[nodeTypeName]"]');
        $form = $field->closest('form')?->form() ?? self::fail('No transtype form.');
        $form[(string) $field->attr('name')]->select('Neutral');

        $listener = new class {
            public function preFlush(): void
            {
                throw new \TypeError('Not an \Exception.');
            }
        };
        $this->em()->getEventManager()->addEventListener(Events::preFlush, $listener);
        try {
            $this->client->submit($form);
        } finally {
            $this->em()->getEventManager()->removeEventListener(Events::preFlush, $listener);
        }

        self::assertResponseStatusCodeSame(500);
        self::assertFalse($this->em()->getConnection()->isTransactionActive());
    }

    /**
     * What the kernel does before it handles another request.
     */
    private function endRequest(): void
    {
        static::getContainer()->get('services_resetter')->reset();
    }

    private function isReset(string $id): bool
    {
        $service = static::getContainer()->get($id);
        $property = new \ReflectionProperty($service, 'feed');
        $property->setValue($service, ['id' => 'previous']);
        $this->endRequest();

        return null === $property->getValue($service);
    }

    private function file(): File
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'worker_state_').'.txt';
        file_put_contents($path, uniqid());

        return new File($path);
    }

    private function login(): void
    {
        $user = new User();
        $user->setUsername('worker-state-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_SUPERADMIN']);
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        $this->client->loginUser($user, 'main');
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
