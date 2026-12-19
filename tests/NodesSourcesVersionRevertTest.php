<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Entity\UserLogEntry;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Repository\UserLogEntryRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Reverting a node-source to a former version restores its dates as date objects.
 */
final class NodesSourcesVersionRevertTest extends WebTestCase
{
    private KernelBrowser $client;
    private string $token;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    /** @var list<array{class-string, int}> */
    private array $logged = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->token = substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach ($this->logged as [$class, $id]) {
            foreach ($em->getRepository(UserLogEntry::class)->findBy(['objectClass' => $class, 'objectId' => (string) $id]) as $log) {
                $em->remove($log);
            }
            $em->flush();
        }
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    public function testRevertRestoresPublishedAtAsDateTime(): void
    {
        $original = new \DateTime('2024-03-04 05:06:07');
        $source = $this->createVersionedSource($original);
        $sourceId = (int) $source->getId();
        $this->em()->clear();

        $source = $this->em()->find($source::class, $sourceId);
        self::assertInstanceOf(NodesSources::class, $source);
        /** @var UserLogEntryRepository $repository */
        $repository = $this->em()->getRepository(UserLogEntry::class);
        $repository->revert($source, 1);

        self::assertInstanceOf(\DateTime::class, $source->getPublishedAt());
        self::assertEquals($original, $source->getPublishedAt());
        self::assertSame('First title', $source->getTitle());
    }

    public function testBackofficeShowsFormerVersion(): void
    {
        $source = $this->createVersionedSource(new \DateTime('2024-03-04 05:06:07'));
        $nodeId = (int) $source->getNode()->getId();
        $translationId = (int) $source->getTranslation()->getId();
        $this->em()->clear();

        $this->login();
        $this->client->request('GET', '/rz-admin/nodes/edit/'.$nodeId.'/source/'.$translationId, ['version' => 1]);
        self::assertResponseIsSuccessful();
    }

    public function testNormalizeLegacyDate(): void
    {
        $legacy = unserialize(serialize(['date' => new \DateTime('2024-03-04 05:06:07'), 'object' => new \ArrayObject()]), ['allowed_classes' => false]);
        self::assertIsArray($legacy);
        $expected = json_decode((string) json_encode(new \DateTime('2024-03-04 05:06:07')), true);

        // The incomplete object of the legacy data, then its JSON form as converted by former 2.8 migrations.
        self::assertSame($expected, UserLogEntryRepository::normalizeLegacyDate($legacy['date']));
        self::assertSame($expected, UserLogEntryRepository::normalizeLegacyDate(json_decode((string) json_encode($legacy['date']), true)));
        // Only dates are normalized.
        self::assertSame($legacy['object'], UserLogEntryRepository::normalizeLegacyDate($legacy['object']));
        $notADate = ['__PHP_Incomplete_Class_Name' => 'App\Foo', 'date' => 'x', 'timezone_type' => 3, 'timezone' => 'UTC'];
        self::assertSame($notADate, UserLogEntryRepository::normalizeLegacyDate($notADate));
        self::assertSame($expected, UserLogEntryRepository::normalizeLegacyDate($expected));
    }

    public function testLegacyConvertedDateIsRevived(): void
    {
        $original = new \DateTime('2024-03-04 05:06:07');
        $source = $this->createVersionedSource($original);
        $sourceId = (int) $source->getId();
        /** @var UserLogEntryRepository $repository */
        $repository = $this->em()->getRepository(UserLogEntry::class);
        $entry = $repository->findOneBy(['objectClass' => $source::class, 'objectId' => (string) $sourceId, 'version' => 1]);
        self::assertInstanceOf(UserLogEntry::class, $entry);
        // Dates of 2.7 data as first converted by Version20260602204708: JSON-encoded incomplete objects.
        $legacy = unserialize(serialize($original), ['allowed_classes' => false]);
        $entry->setData([...$entry->getData() ?? [], 'publishedAt' => json_decode((string) json_encode($legacy), true)]);
        $this->em()->flush();
        $nodeId = (int) $source->getNode()->getId();
        $translationId = (int) $source->getTranslation()->getId();
        $this->em()->clear();

        $source = $this->em()->find($source::class, $sourceId);
        self::assertInstanceOf(NodesSources::class, $source);
        $state = $repository->findVersionState($source, (string) $sourceId, 1);
        self::assertNotNull($state);
        self::assertInstanceOf(\DateTime::class, $state[1]['publishedAt']);
        self::assertEquals($original, $state[1]['publishedAt']);

        $this->login();
        $this->client->request('GET', '/rz-admin/nodes/edit/'.$nodeId.'/source/'.$translationId, ['version' => 1]);
        self::assertResponseIsSuccessful();
    }

    private function createVersionedSource(\DateTime $publishedAt): NodesSources
    {
        $container = static::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        $source = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $nodeType,
            translation: $translation,
            flush: false,
        );
        $source->getNode()->setNodeName('version-revert-'.$this->token);
        $source->setTitle('First title');
        $source->setPublishedAt(clone $publishedAt);
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $source->getNode()->getId()];
        $this->logged[] = [$source::class, (int) $source->getId()];

        $source->setTitle('Second title');
        $source->setPublishedAt(new \DateTime('2025-01-01 00:00:00'));
        $this->em()->flush();

        return $source;
    }

    private function login(): void
    {
        $user = new User();
        $user->setUsername('version-revert-'.$this->token.'@test.test');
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
