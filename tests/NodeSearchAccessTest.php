<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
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
    private KernelBrowser $client;
    private string $token;
    private Node $chroot;
    private NodesSources $inside;
    private NodesSources $outside;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->token = substr(md5(uniqid('', true)), 0, 10);
        // Node offspring ids are cached: node ids restart with each test database.
        static::getContainer()->get('cache.app')->clear();

        $this->chroot = $this->createSource('chroot')->getNode();
        $this->inside = $this->createSource('inside', $this->chroot);
        $this->outside = $this->createSource('outside');
    }

    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach ($this->tagNames() as $tagName) {
            $tag = static::getContainer()->get(TagRepository::class)->findByPath($tagName);
            if (null !== $tag) {
                $this->created[] = [Tag::class, (int) $tag->getId()];
            }
        }
        // Reverse order: tags, then users (they reference their chroot), then child nodes before parents.
        foreach (array_reverse($this->created) as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }
        static::getContainer()->get('cache.app')->clear();

        parent::tearDown();
    }

    public function testSearchRequiresNodeSearchPermission(): void
    {
        $this->client->loginUser($this->createUser(['ROLE_BACKEND_USER']), 'main');

        $this->client->request('GET', '/rz-admin/search');
        self::assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/rz-admin/search/Page');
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

        $crawler = $this->client->request('GET', '/rz-admin/search/Page');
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
        [$deniedName, $allowedName] = $this->tagNames();

        $this->client->loginUser($this->createUser(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']), 'main');
        $this->submitBulkTag($this->inside->getNode(), $deniedName);
        self::assertResponseRedirects();
        self::assertNull(static::getContainer()->get(TagRepository::class)->findByPath($deniedName));

        $this->client->loginUser($this->createUser(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_TAGS']), 'main');
        $this->submitBulkTag($this->inside->getNode(), $allowedName);
        self::assertResponseRedirects();
        self::assertNotNull(static::getContainer()->get(TagRepository::class)->findByPath($allowedName));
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

    /**
     * @return array{string, string}
     */
    private function tagNames(): array
    {
        return ['srch-'.$this->token.'-denied', 'srch-'.$this->token.'-allowed'];
    }

    private function createTag(): Tag
    {
        $tag = new Tag();
        $tag->setTagName('srch-'.$this->token.'-existing');
        $this->em()->persist($tag);
        $this->em()->flush();
        $this->created[] = [Tag::class, (int) $tag->getId()];

        return $tag;
    }

    private function createSource(string $suffix, ?Node $parent = null): NodesSources
    {
        $container = static::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        $source = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $nodeType,
            translation: $translation,
            parent: $parent,
        );
        $source->getNode()->setNodeName('srch-'.$this->token.'-'.$suffix);
        $source->setTitle('srch '.$this->token.' '.$suffix);
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $source->getNode()->getId()];

        return $source;
    }

    /**
     * @param array<string> $roles
     */
    private function createUser(array $roles, ?Node $chroot = null): User
    {
        $user = new User();
        $user->setUsername('node-search-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        foreach ($roles as $role) {
            $user->addRoleEntity($this->em()->getRepository(Role::class)->findOneByName($role));
        }
        $user->setEnabled(true);
        $user->setChroot($chroot);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
