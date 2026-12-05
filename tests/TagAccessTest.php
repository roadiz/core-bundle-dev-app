<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodeRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Back-office tag pages and actions grant and deny access from the tags roles:
 * each page keeps the exact roles it required before going through TagVoter.
 */
final class TagAccessTest extends WebTestCase
{
    private const array ROLE_SETS = [
        'backend user only' => [],
        'tags' => ['ROLE_ACCESS_TAGS'],
        'tags delete' => ['ROLE_ACCESS_TAGS_DELETE'],
        'nodes' => ['ROLE_ACCESS_NODES'],
        'nodes + tags' => ['ROLE_ACCESS_NODES', 'ROLE_ACCESS_TAGS'],
        'superadmin' => ['ROLE_SUPERADMIN'],
    ];

    private KernelBrowser $client;
    private string $token;

    /** @var list<array{class-string, int}> */
    private array $created = [];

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
        // Tags created by requests are looked up by name, nodes created by requests by their tag.
        $created = [];
        foreach ($this->em()->getRepository(Tag::class)->findAll() as $tag) {
            if (str_starts_with((string) $tag->getTagName(), 'tag-access-'.$this->token)) {
                foreach (static::getContainer()->get(AllStatusesNodeRepository::class)->findBy(['tags' => $tag]) as $node) {
                    $created[] = [Node::class, (int) $node->getId()];
                }
                $created[] = [Tag::class, (int) $tag->getId()];
            }
        }
        foreach ([...$created, ...array_reverse($this->created)] as [$class, $id]) {
            $entity = $em->find($class, $id);
            if (null !== $entity) {
                $em->remove($entity);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, list<string>, int}>
     */
    public static function pageProvider(): iterable
    {
        $tags = ['ROLE_ACCESS_TAGS'];
        $delete = ['ROLE_ACCESS_TAGS_DELETE'];

        yield 'tag list' => ['/rz-admin/tags', $tags, 200];
        yield 'tag add at root' => ['/rz-admin/tags/add', $tags, 200];
        yield 'tag edit' => ['/rz-admin/tags/edit/{tag}', $tags, 200];
        yield 'tag edit translation' => ['/rz-admin/tags/edit/{tag}/translation/{translation}', $tags, 200];
        yield 'tag settings' => ['/rz-admin/tags/edit/{tag}/settings', $tags, 200];
        yield 'tag tree' => ['/rz-admin/tags/tree/{tag}', $tags, 200];
        yield 'tag nodes' => ['/rz-admin/tags/edit/{tag}/nodes', $tags, 200];
        yield 'tag add child' => ['/rz-admin/tags/add-child/{tag}', $tags, 200];
        yield 'tag add multiple children' => ['/rz-admin/tags/add-multiple-child/{tag}', $tags, 200];
        yield 'tag delete' => ['/rz-admin/tags/delete/{tag}', $delete, 200];
        yield 'tag bulk delete' => ['/rz-admin/tags/bulk-delete?deleteForm%5BtagsIds%5D=%5B{tag}%5D&deleteForm%5Breferer%5D=%2Frz-admin%2Ftags', $delete, 200];
        yield 'ajax tag tree' => ['/rz-admin/ajax/tags/tree?_action=requestTagTree&parentTagId={tag}', $tags, 200];
        yield 'ajax main tag tree' => ['/rz-admin/ajax/tags/tree?_action=requestMainTagTree', $tags, 200];
        yield 'ajax tag explorer' => ['/rz-admin/ajax/tag/explore', $tags, 200];
        yield 'ajax tag explorer by ids' => ['/rz-admin/ajax/tag/explore/array?ids%5B%5D={tag}', $tags, 200];
        yield 'ajax tag explorer list' => ['/rz-admin/ajax/tag/explore/list?tagId={tag}', $tags, 200];
        yield 'ajax tag search' => ['/rz-admin/ajax/tag/search?search={tagName}', $tags, 200];
        // Node tags edition requires one of the nodes or tags roles (NodeVoter::EDIT_TAGS).
        yield 'node tags' => ['/rz-admin/nodes/edit/{node}/tags', ['ROLE_ACCESS_NODES', 'ROLE_ACCESS_TAGS'], 200];
    }

    /**
     * @dataProvider pageProvider
     *
     * @param list<string> $required one of these roles is required
     */
    public function testPageIsGrantedFromItsRolesOnly(string $page, array $required, int $grantedStatus): void
    {
        $tag = $this->createTag();
        $url = strtr($page, [
            '{tag}' => (string) $tag->getId(),
            '{tagName}' => (string) $tag->getTagName(),
            '{node}' => (string) $this->createSource()->getNode()->getId(),
            '{translation}' => (string) $this->defaultTranslation()->getId(),
        ]);

        foreach (self::ROLE_SETS as $label => $roles) {
            // Pages may leave unsaved entities behind (e.g. a new child tag).
            $this->em()->clear();
            $this->client->loginUser($this->createUser($roles), 'main');
            $this->client->request('GET', $url);

            self::assertSame(
                $this->isGranted($roles, $required) ? $grantedStatus : 403,
                $this->client->getResponse()->getStatusCode(),
                $label
            );
        }
    }

    public function testLockedTagCannotBeDeleted(): void
    {
        $tag = $this->createTag(locked: true);

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $this->client->request('GET', '/rz-admin/tags/delete/'.$tag->getId());

            self::assertSame(
                // The locked check throws a routing exception, rendered as a 500.
                $this->isGranted($roles, ['ROLE_ACCESS_TAGS_DELETE']) ? 500 : 403,
                $this->client->getResponse()->getStatusCode(),
                $label
            );
        }
    }

    public function testBulkDeleteSkipsLockedTags(): void
    {
        $tag = $this->createTag();
        $locked = $this->createTag(locked: true);
        $ids = json_encode([$tag->getId(), $locked->getId()], flags: JSON_THROW_ON_ERROR);

        $this->client->loginUser($this->createUser(['ROLE_ACCESS_TAGS_DELETE']), 'main');
        $crawler = $this->client->request('GET', '/rz-admin/tags/bulk-delete', ['deleteForm' => ['tagsIds' => $ids, 'referer' => '/rz-admin/tags']]);
        self::assertResponseIsSuccessful();
        $csrf = $crawler->filter('input[name="deleteForm[_token]"]')->attr('value');

        $this->client->request('POST', '/rz-admin/tags/bulk-delete', [
            'deleteForm' => ['tagsIds' => $ids, 'referer' => '/rz-admin/tags', '_token' => $csrf],
        ]);
        self::assertResponseRedirects('/rz-admin/tags');

        $this->em()->clear();
        self::assertNull($this->em()->find(Tag::class, $tag->getId()));
        self::assertNotNull($this->em()->find(Tag::class, $locked->getId()));
    }

    public function testTagPositionIsGrantedFromTagsRoleOnly(): void
    {
        $parent = $this->createTag();
        $tag = $this->createTag();

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $this->client->jsonRequest('POST', '/rz-admin/ajax/tag/position', [
                'csrfToken' => $this->ajaxToken(),
                'id' => $tag->getId(),
                'newParentId' => $parent->getId(),
                'firstPosition' => true,
            ]);

            self::assertSame(
                $this->isGranted($roles, ['ROLE_ACCESS_TAGS']) ? 206 : 403,
                $this->client->getResponse()->getStatusCode(),
                $label
            );
        }

        $this->em()->clear();
        self::assertSame($parent->getId(), $this->em()->find(Tag::class, $tag->getId())?->getParent()?->getId());
    }

    public function testMissingTagPositionIsDeniedWithoutRole(): void
    {
        $this->client->loginUser($this->createUser([]), 'main');
        $this->client->jsonRequest('POST', '/rz-admin/ajax/tag/position', [
            'csrfToken' => $this->ajaxToken(),
            'id' => 999999999,
            'firstPosition' => true,
        ]);

        self::assertResponseStatusCodeSame(403);
    }

    public function testAjaxTagCreationIsGrantedFromTagsRoleOnly(): void
    {
        $i = 0;
        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $this->client->jsonRequest('POST', '/rz-admin/ajax/tag/create', [
                'csrfToken' => $this->ajaxToken(),
                'tagName' => 'tag-access-'.$this->token.'-ajax-'.++$i,
            ]);

            self::assertSame(
                $this->isGranted($roles, ['ROLE_ACCESS_TAGS']) ? 201 : 403,
                $this->client->getResponse()->getStatusCode(),
                $label
            );
        }
    }

    public function testNodeTagsFormAttachesTagWithNodesOrTagsRole(): void
    {
        $tag = $this->createTag();

        foreach (self::ROLE_SETS as $label => $roles) {
            $node = $this->createSource()->getNode();
            $this->client->loginUser($this->createUser($roles), 'main');
            $crawler = $this->client->request('GET', '/rz-admin/nodes/edit/'.$node->getId().'/tags');
            if (!$this->isGranted($roles, ['ROLE_ACCESS_NODES', 'ROLE_ACCESS_TAGS'])) {
                self::assertResponseStatusCodeSame(403, $label);
                continue;
            }
            $csrf = $crawler->filter('input[name="node_tags[_token]"]')->attr('value');

            $this->client->request('POST', '/rz-admin/nodes/edit/'.$node->getId().'/tags', [
                'node_tags' => ['nodesTags' => [(string) $tag->getId()], '_token' => $csrf],
            ]);

            self::assertResponseRedirects('/rz-admin/nodes/edit/'.$node->getId().'/tags', null, $label);
            self::assertTrue($this->isTagged($node, $tag), $label);
        }
    }

    public function testNodeCreationWithTagIsGrantedWithNodesAndTagsRoles(): void
    {
        $tag = $this->createTag();
        $parent = $this->createSource()->getNode();

        foreach (self::ROLE_SETS as $label => $roles) {
            $this->client->loginUser($this->createUser($roles), 'main');
            $this->client->jsonRequest('POST', '/rz-admin/nodes/create', [
                'csrfToken' => $this->ajaxToken(),
                'nodeTypeName' => 'Page',
                'parentNodeId' => $parent->getId(),
                'translationId' => $this->defaultTranslation()->getId(),
                'tagId' => $tag->getId(),
            ]);

            // Denials are turned into a 422 by the controller.
            self::assertSame(
                $this->isGranted($roles, ['ROLE_ACCESS_NODES']) && $this->isGranted($roles, ['ROLE_ACCESS_TAGS']) ? 201 : 422,
                $this->client->getResponse()->getStatusCode(),
                $label
            );
        }
    }

    /**
     * @param list<string> $roles
     * @param list<string> $required one of these roles is required
     */
    private function isGranted(array $roles, array $required): bool
    {
        return \in_array('ROLE_SUPERADMIN', $roles, true) || [] !== array_intersect($required, $roles);
    }

    private function isTagged(Node $node, Tag $tag): bool
    {
        $this->em()->clear();
        $reloaded = $this->em()->find(Node::class, $node->getId());
        self::assertNotNull($reloaded);

        return \in_array($tag->getId(), array_map(fn (Tag $t) => $t->getId(), $reloaded->getTags()->toArray()), true);
    }

    private function createTag(bool $locked = false): Tag
    {
        $tag = new Tag();
        $tag->setTagName('tag-access-'.$this->token.'-'.uniqid());
        $tag->setLocked($locked);
        $this->em()->persist($tag);
        $translatedTag = new TagTranslation($tag, $this->defaultTranslation());
        $translatedTag->setName((string) $tag->getTagName());
        $this->em()->persist($translatedTag);
        $this->em()->flush();
        $this->created[] = [Tag::class, (int) $tag->getId()];

        return $tag;
    }

    private function createSource(): NodesSources
    {
        $container = static::getContainer();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        self::assertNotNull($nodeType);

        $source = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $nodeType,
            translation: $this->defaultTranslation(),
        );
        $source->getNode()->setNodeName('tag-access-'.$this->token.'-'.uniqid());
        $this->em()->flush();
        $this->created[] = [Node::class, (int) $source->getNode()->getId()];

        return $source;
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(array $roles): User
    {
        $user = new User();
        $user->setUsername('tag-access-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setUserRoles(['ROLE_BACKEND_USER', ...$roles]);
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }

    private function defaultTranslation(): Translation
    {
        $translation = $this->em()->getRepository(Translation::class)->findDefault();
        self::assertNotNull($translation);

        return $translation;
    }

    private function ajaxToken(): string
    {
        $this->client->request('GET', '/rz-admin');
        preg_match("/ajaxToken['\"]?\s*:\s*'([^']+)'/", (string) $this->client->getResponse()->getContent(), $matches);
        self::assertArrayHasKey(1, $matches, 'ajaxToken must be present in the rendered dashboard');

        return $matches[1];
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
