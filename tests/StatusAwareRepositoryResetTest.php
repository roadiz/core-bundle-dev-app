<?php

declare(strict_types=1);

namespace App\Tests;

use App\GeneratedEntity\Repository\NSPageRepository;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\NodeRepository;
use RZ\Roadiz\CoreBundle\Repository\NodesSourcesRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Status flags of node repositories never outlive the request that set them.
 */
final class StatusAwareRepositoryResetTest extends WebTestCase
{
    private KernelBrowser $client;
    private string $token;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // Same kernel for every request, as a long-running worker.
        $this->client->disableReboot();
        $this->token = substr(md5(uniqid('', true)), 0, 10);
    }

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

    public function testAnonymousRequestAfterBackofficeRequestOnlySeesPublishedSources(): void
    {
        $draft = $this->createDraftSource();
        $path = '/' . $draft->getNode()->getNodeName();
        $nodeId = (int) $draft->getNode()->getId();
        $translationId = (int) $draft->getTranslation()->getId();
        $this->em()->clear();

        $this->requestWebResponse($path);
        self::assertResponseStatusCodeSame(404, 'A draft source is not served to anonymous visitors.');

        $this->login();
        $this->client->request('GET', '/rz-admin/nodes/edit/' . $nodeId . '/source/' . $translationId);
        self::assertResponseIsSuccessful();
        $this->client->getCookieJar()->clear();

        $this->requestWebResponse($path);
        self::assertResponseStatusCodeSame(
            404,
            'A draft source is not served to anonymous visitors after a back-office request.'
        );
    }

    public function testServicesResetterClearsStatusFlags(): void
    {
        $container = static::getContainer();
        $repositories = [
            $container->get(NodeRepository::class),
            $container->get(NodesSourcesRepository::class),
            $container->get(NSPageRepository::class),
        ];
        foreach ($repositories as $repository) {
            $repository->setDisplayingNotPublishedNodes(true)->setDisplayingAllNodesStatuses(true);
        }

        $container->get('services_resetter')->reset();

        foreach ($repositories as $repository) {
            self::assertFalse($repository->isDisplayingNotPublishedNodes(), $repository::class);
            self::assertFalse($repository->isDisplayingAllNodesStatuses(), $repository::class);
        }
    }

    public function testFindOneWithoutSecurityRestoresStatusFlags(): void
    {
        $draft = $this->createDraftSource();
        $nodeName = (string) $draft->getNode()->getNodeName();
        $nodeId = (int) $draft->getNode()->getId();
        $repository = static::getContainer()->get(NodeRepository::class);
        // Node creation checks names across statuses in this same request.
        $repository->setDisplayingNotPublishedNodes(false);

        self::assertNotNull(
            $repository->findOneWithoutSecurity(['nodeName' => $nodeName]),
            'A draft node is found by name without status filtering.'
        );
        self::assertFalse($repository->isDisplayingAllNodesStatuses());
        self::assertNotNull(
            $repository->findOneWithoutSecurity(['id' => $nodeId]),
            'A draft node is found by other criteria without status filtering.'
        );
        self::assertFalse($repository->isDisplayingAllNodesStatuses());
        self::assertNull($repository->findOneBy(['nodeName' => $nodeName]), 'Later reads filter on status again.');

        $repository->setDisplayingAllNodesStatuses(true);
        $repository->findOneWithoutSecurity(['id' => $nodeId]);
        self::assertTrue($repository->isDisplayingAllNodesStatuses(), 'A flag set by the caller is kept.');
        $repository->setDisplayingAllNodesStatuses(false);
    }

    private function requestWebResponse(string $path): void
    {
        $this->client->request(
            'GET',
            '/api/web_response_by_path',
            ['path' => $path],
            [],
            ['HTTP_ACCEPT' => 'application/ld+json']
        );
    }

    private function createDraftSource(): NodesSources
    {
        $container = static::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        $source = $container->get(UniqueNodeGenerator::class)->generate($nodeType, $translation);
        $source->setPublishedAt(new \DateTime('-1 day'));
        $source->getNode()->setNodeName('status-reset-' . $this->token);
        $source->getNode()->setStatus(Node::DRAFT);
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $source->getNode()->getId()];

        return $source;
    }

    private function login(): void
    {
        $user = new User();
        $user->setUsername('status-reset-' . $this->token . '@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        foreach (['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_SUPERADMIN'] as $role) {
            $user->addRoleEntity($this->em()->getRepository(Role::class)->findOneByName($role));
        }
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
