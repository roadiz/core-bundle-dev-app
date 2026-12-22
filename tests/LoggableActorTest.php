<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Gedmo\Loggable\LoggableListener;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Entity\UserLogEntry;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use RZ\Roadiz\CoreBundle\Repository\UserLogEntryRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * Versioned entity changes are logged under the username set explicitly, or else under
 * the user of the current security token, read at flush time.
 */
final class LoggableActorTest extends WebTestCase
{
    private KernelBrowser $client;
    private string $token;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        // Same kernel for every request, as a long-running worker.
        $this->client->disableReboot();
        $this->token = substr(md5(uniqid('', true)), 0, 10);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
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

    public function testExplicitUsernameThenTokenThenNoUsername(): void
    {
        $sourceId = $this->createSource();
        $container = static::getContainer();
        $this->setToken('token-user-'.$this->token);

        $container->get(LoggableListener::class)->setUsername('explicit-'.$this->token);
        self::assertSame('explicit-'.$this->token, $this->updateTitleAndGetLoggedUsername($sourceId), 'An explicit username wins over the token.');

        // Between two requests or messages of a worker: explicit username and token are cleared.
        $container->get('services_resetter')->reset();
        self::assertNull($this->updateTitleAndGetLoggedUsername($sourceId), 'Without explicit username nor token, no username is logged.');

        $this->setToken('token-user-'.$this->token);
        self::assertSame('token-user-'.$this->token, $this->updateTitleAndGetLoggedUsername($sourceId), 'A token set outside an HTTP request is used.');
    }

    public function testAnonymousRequestAfterAuthenticatedRequestLogsNoUsername(): void
    {
        $sourceId = $this->createSource();

        $username = $this->login();
        $this->client->request('GET', '/rz-admin');
        self::assertResponseIsSuccessful();
        self::assertSame($username, $this->updateTitleAndGetLoggedUsername($sourceId), 'Changes are logged under the authenticated user.');

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/rz-admin/login');
        self::assertResponseIsSuccessful();
        self::assertNull($this->updateTitleAndGetLoggedUsername($sourceId), 'Changes after an anonymous request are logged without username.');
    }

    /**
     * The entries waiting for an identifier are indexed by object id: left by a failed flush, they would apply to
     * unrelated objects of the next request or message.
     */
    public function testEntriesOfAFailedFlushDoNotOutliveTheRequest(): void
    {
        $em = $this->em();
        $source = $em->find(NodesSources::class, $this->createSource());
        self::assertNotNull($source);
        $em->persist(new ($source::class)($source->getNode(), $source->getTranslation()));
        try {
            $em->flush();
            self::fail('A node has one source per translation.');
        } catch (UniqueConstraintViolationException) {
        }
        self::assertNotSame([], $this->pendingEntries('pendingLogEntryInserts'));

        static::getContainer()->get('services_resetter')->reset();
        self::assertSame([], $this->pendingEntries('pendingLogEntryInserts'));
        self::assertSame([], $this->pendingEntries('pendingRelatedObjects'));
    }

    /**
     * @return array<int, mixed>
     */
    private function pendingEntries(string $property): array
    {
        return (new \ReflectionProperty(LoggableListener::class, $property))->getValue(static::getContainer()->get(LoggableListener::class));
    }

    private function setToken(string $username): void
    {
        static::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken(
            new InMemoryUser($username, null, ['ROLE_BACKEND_USER']),
            'main',
            ['ROLE_BACKEND_USER'],
        ));
    }

    private function updateTitleAndGetLoggedUsername(int $sourceId): ?string
    {
        $em = $this->em();
        $em->clear();
        $source = $em->find(NodesSources::class, $sourceId);
        self::assertNotNull($source);
        $source->setTitle('Loggable actor '.uniqid());
        $em->flush();

        /** @var UserLogEntryRepository $repository */
        $repository = $em->getRepository(UserLogEntry::class);
        $entries = $repository->getLogEntries($source);
        self::assertNotEmpty($entries);

        return $entries[0]->getUsername();
    }

    private function createSource(): int
    {
        $container = static::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        $source = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $nodeType,
            translation: $translation,
        );
        $source->getNode()->setNodeName('loggable-actor-'.$this->token);
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $source->getNode()->getId()];

        return (int) $source->getId();
    }

    private function login(): string
    {
        $user = new User();
        $user->setUsername('loggable-actor-'.$this->token.'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        foreach (['ROLE_BACKEND_USER', 'ROLE_SUPERADMIN'] as $role) {
            $user->addRoleEntity($this->em()->getRepository(Role::class)->findOneByName($role));
        }
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        $this->client->loginUser($user, 'main');

        return $user->getUserIdentifier();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
