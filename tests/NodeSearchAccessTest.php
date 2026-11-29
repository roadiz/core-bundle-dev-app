<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TagRepository;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Back-office node search and bulk tagging follow node access rules:
 * search requires the node search permission, results and CSV exports stay
 * inside the user chroot, bulk tagging requires tag edition on each node and
 * creating a new tag requires the tags role.
 */
final class NodeSearchAccessTest extends WebTestCase
{
    /**
     * Removal order: tags, then users (they reference their chroot), then nodes.
     */
    private const CLEANUP = [Tag::class, User::class, Node::class];

    private KernelBrowser $client;
    private string $token;
    private Node $chroot;
    private NodesSources $inside;
    private NodesSources $outside;

    /**
     * @var array<class-string, list<int>>
     */
    private array $existingIds = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        foreach (self::CLEANUP as $class) {
            $this->existingIds[$class] = $this->ids($class);
        }
        $this->token = substr(md5(uniqid('', true)), 0, 10);
        // Node offspring ids are cached.
        $this->clearAppCache();

        $this->chroot = $this->createSource('chroot')->getNode();
        $this->inside = $this->createSource('inside', $this->chroot);
        $this->outside = $this->createSource('outside');
    }

    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach (self::CLEANUP as $class) {
            $ids = array_diff($this->ids($class), $this->existingIds[$class]);
            // Children were created after their parent: remove them first.
            rsort($ids);
            foreach ($ids as $id) {
                $entity = $em->find($class, $id);
                if (null !== $entity) {
                    $em->remove($entity);
                    $em->flush();
                }
            }
        }
        $this->clearAppCache();
        parent::tearDown();
    }

    public function testSearchRequiresNodeSearchPermission(): void
    {
        $this->client->loginUser($this->createUser(['ROLE_BACKEND_USER']), 'main');

        $this->client->request('GET', '/rz-admin/search');
        self::assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/rz-admin/search/' . $this->pageType()->getId());
        self::assertResponseStatusCodeSame(403);
    }

    public function testNodeSearchIsLimitedToChroot(): void
    {
        $this->client->loginUser($this->createUser(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES'], $this->chroot), 'main');

        $crawler = $this->client->request('GET', '/rz-admin/search');
        self::assertResponseIsSuccessful();
        $form = $crawler->selectButton('form_search')->form();
        $form['form[nodeName_group][nodeName]'] = $this->token;
        $this->client->submit($form);
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getInternalResponse()->getContent();

        self::assertStringContainsString((string) $this->inside->getTitle(), $html);
        self::assertStringNotContainsString((string) $this->outside->getTitle(), $html);
    }

    public function testNodeSourceExportIsLimitedToChroot(): void
    {
        $this->client->loginUser($this->createUser(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES'], $this->chroot), 'main');

        $crawler = $this->client->request('GET', '/rz-admin/search/' . $this->pageType()->getId());
        self::assertResponseIsSuccessful();
        $form = $crawler->selectButton('form_export')->form();
        $form['form[title_group][title]'] = $this->token;
        $this->client->submit($form);
        self::assertResponseIsSuccessful();
        $csv = (string) $this->client->getInternalResponse()->getContent();

        self::assertStringContainsString((string) $this->inside->getTitle(), $csv);
        self::assertStringNotContainsString((string) $this->outside->getTitle(), $csv);
    }

    public function testBulkTagOutsideChrootIsDenied(): void
    {
        $tag = $this->createTag();
        $this->client->loginUser($this->createUser(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES'], $this->chroot), 'main');

        $this->submitBulkTag($this->outside->getNode(), (string) $tag->getTagName());

        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->isTagged($this->outside->getNode(), $tag));
    }

    public function testBulkTagInsideChrootLinksExistingTag(): void
    {
        $tag = $this->createTag();
        $this->client->loginUser($this->createUser(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES'], $this->chroot), 'main');

        $this->submitBulkTag($this->inside->getNode(), (string) $tag->getTagName());

        self::assertResponseRedirects();
        self::assertTrue($this->isTagged($this->inside->getNode(), $tag));
    }

    public function testBulkTagCreatesMissingTagOnlyWithTagsRole(): void
    {
        $deniedName = 'srch-' . $this->token . '-denied';
        $allowedName = 'srch-' . $this->token . '-allowed';

        $this->client->loginUser($this->createUser(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']), 'main');
        $this->submitBulkTag($this->inside->getNode(), $deniedName);
        self::assertResponseRedirects();
        self::assertNull($this->service(TagRepository::class)->findByPath($deniedName));

        $this->client->loginUser($this->createUser(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_TAGS']), 'main');
        $this->submitBulkTag($this->inside->getNode(), $allowedName);
        self::assertResponseRedirects();
        self::assertNotNull($this->service(TagRepository::class)->findByPath($allowedName));
    }

    /**
     * Bulk tag form of the node tree (the user chroot tree, or the root tree).
     */
    private function submitBulkTag(Node $node, string $tagPath): void
    {
        $crawler = $this->client->request('GET', '/rz-admin/nodes/tree');
        self::assertResponseIsSuccessful();
        $csrf = $crawler->filter('input[name="tagForm[_token]"]')->attr('value');

        $this->client->request('POST', '/rz-admin/nodes/tree', [
            'tagForm' => [
                'nodesIds' => (string) $node->getId(),
                'tagsPaths' => $tagPath,
                'submitTag' => '',
                '_token' => $csrf,
            ],
        ]);
    }

    private function isTagged(Node $node, Tag $tag): bool
    {
        $this->em()->clear();
        $reloaded = $this->em()->find(Node::class, $node->getId());
        self::assertNotNull($reloaded);

        return in_array($tag->getId(), array_map(fn (Tag $t) => $t->getId(), $reloaded->getTags()->toArray()), true);
    }

    private function createTag(): Tag
    {
        $tag = new Tag();
        $tag->setTagName('srch-' . $this->token . '-existing');
        $this->em()->persist($tag);
        $this->em()->flush();

        return $tag;
    }

    private function pageType(): NodeType
    {
        $nodeType = $this->service(NodeTypes::class)->get('Page');
        self::assertInstanceOf(NodeType::class, $nodeType);

        return $nodeType;
    }

    private function createSource(string $suffix, ?Node $parent = null): NodesSources
    {
        $translation = $this->service(TranslationRepository::class)->findDefault();
        self::assertNotNull($translation);

        $source = $this->service(UniqueNodeGenerator::class)
            ->generate(nodeType: $this->pageType(), translation: $translation, parent: $parent);
        $source->getNode()->setNodeName('srch-' . $this->token . '-' . $suffix);
        $source->setTitle('srch ' . $this->token . ' ' . $suffix);
        $this->em()->flush();

        return $source;
    }

    /**
     * @param array<string> $roles
     */
    private function createUser(array $roles, ?Node $chroot = null): User
    {
        $user = new User();
        $user->setUsername('node-search-' . uniqid() . '@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        foreach ($roles as $name) {
            $role = $this->em()->getRepository(Role::class)->findOneBy(['name' => $name]);
            self::assertInstanceOf(Role::class, $role);
            $user->addRoleEntity($role);
        }
        $user->setEnabled(true);
        $user->setChroot($chroot);
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    /**
     * @param class-string $class
     *
     * @return list<int>
     */
    private function ids(string $class): array
    {
        return array_map('intval', $this->em()->createQueryBuilder()
            ->select('e.id')->from($class, 'e')
            ->getQuery()->getSingleColumnResult());
    }

    private function em(): EntityManagerInterface
    {
        return $this->service(EntityManagerInterface::class);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private function service(string $id): object
    {
        $service = self::getContainer()->get($id);
        self::assertInstanceOf($id, $service);

        return $service;
    }

    private function clearAppCache(): void
    {
        $cache = self::getContainer()->get('cache.app');
        self::assertInstanceOf(CacheItemPoolInterface::class, $cache);
        $cache->clear();
    }
}
