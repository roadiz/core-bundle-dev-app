<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodeRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Back-office listings never answer with a server error: their sort links name mapped fields, and a
 * node-type listing whose container node is missing is not found.
 */
final class BackofficeListPagesTest extends WebTestCase
{
    private KernelBrowser $client;
    private ?User $user = null;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (null !== $this->user) {
            $em = $this->em();
            $user = $em->find(User::class, $this->user->getId());
            if (null !== $user) {
                $em->remove($user);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sortableListProvider(): iterable
    {
        yield 'folders' => ['/rz-admin/folders'];
        yield 'attribute groups' => ['/rz-admin/attributes/groups'];
    }

    /**
     * @dataProvider sortableListProvider
     */
    public function testSortLinksAreNotServerErrors(string $path): void
    {
        $this->login();
        $crawler = $this->client->request('GET', $path);
        self::assertResponseIsSuccessful();

        $links = $crawler->filter('thead a[href*="field="]');
        self::assertGreaterThan(0, $links->count());
        foreach ($links->links() as $link) {
            $this->client->click($link);
            self::assertResponseIsSuccessful($link->getUri());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unknownSortFieldProvider(): iterable
    {
        yield 'entity list' => ['/rz-admin/folders'];
        yield 'log list' => ['/rz-admin/history'];
        yield 'node list' => ['/rz-admin/nodes'];
        yield 'node-sources list' => ['/rz-admin/articles/list'];
        yield 'query builder list' => ['/rz-admin/documents/orphans'];
    }

    /**
     * @dataProvider unknownSortFieldProvider
     */
    public function testUnknownSortFieldsAreIgnored(string $path): void
    {
        $this->login();
        foreach (['notAField', 'node.notAField', 'ns.notAField', 'translation.id'] as $field) {
            $this->client->request('GET', $path, ['field' => $field, 'ordering' => 'ASC']);
            self::assertResponseIsSuccessful($field);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nodeSourcesSortFieldProvider(): iterable
    {
        yield 'node-sources field' => ['title'];
        yield 'prefixed node field' => ['node.position'];
        yield 'bare node field' => ['nodeName'];
    }

    /**
     * @dataProvider nodeSourcesSortFieldProvider
     */
    public function testNodeSourcesListsSortOnSourceAndNodeFields(string $field): void
    {
        $this->login();
        $titles = [];
        foreach (['ASC', 'DESC'] as $ordering) {
            $crawler = $this->client->request('GET', '/rz-admin/articles/list', [
                'field' => $field,
                'ordering' => $ordering,
                'item_per_page' => 100,
            ]);
            self::assertResponseIsSuccessful();
            $titles[$ordering] = $crawler->filter('tbody tr')->each(fn ($row) => trim($row->text()));
        }
        self::assertGreaterThan(1, \count($titles['ASC']));
        self::assertSame(array_reverse($titles['ASC']), $titles['DESC']);
    }

    public function testNodeTypeListWithoutContainerNodeIsNotFound(): void
    {
        $this->login();
        $container = self::getContainer()->get(AllStatusesNodeRepository::class)->findOneByNodeName('articles');
        $container?->setNodeName('articles-renamed-'.uniqid());
        $this->em()->flush();

        try {
            $this->client->request('GET', '/rz-admin/articles/list');
            self::assertResponseStatusCodeSame(404);
        } finally {
            if (null !== $container) {
                $container = $this->em()->find($container::class, $container->getId());
                $container?->setNodeName('articles');
                $this->em()->flush();
            }
        }
    }

    public function testNodeTypeDecoratorAddPageNeedsAnExistingNodeType(): void
    {
        $this->login();
        $this->client->request('GET', '/rz-admin/node-types/decorators/add');
        self::assertResponseStatusCodeSame(404);

        $this->client->request('GET', '/rz-admin/node-types/decorators/add', ['nodeTypeName' => 'NotANodeType']);
        self::assertResponseStatusCodeSame(404);

        $this->client->request('GET', '/rz-admin/node-types/decorators/add', ['nodeTypeName' => 'Page']);
        self::assertResponseIsSuccessful();
    }

    private function login(): void
    {
        $user = new User();
        $user->setUsername('list-pages-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', 'ROLE_SUPERADMIN']);
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->user = $user;
        $this->client->loginUser($user, 'main');
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
