<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\Core\AbstractEntities\LeafInterface;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A tag or a folder cannot be moved under itself or one of its descendants.
 */
final class TreeMoveCycleTest extends WebTestCase
{
    private KernelBrowser $client;
    private string $token;

    /** @var list<array{class-string, int}> */
    private array $created = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->token = substr(md5(uniqid('', true)), 0, 10);
    }

    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        // Reverse order: users first, then children before parents.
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
     * @return iterable<string, array{class-string<Tag|Folder>, string, string}>
     */
    public static function treeProvider(): iterable
    {
        yield 'tag' => [Tag::class, '/rz-admin/ajax/tag/edit/', 'ROLE_ACCESS_TAGS'];
        yield 'folder' => [Folder::class, '/rz-admin/ajax/folder/edit/', 'ROLE_ACCESS_DOCUMENTS'];
    }

    /**
     * @dataProvider treeProvider
     *
     * @param class-string<Tag|Folder> $class
     */
    public function testItemCannotBeMovedUnderItselfOrItsDescendant(string $class, string $url, string $role): void
    {
        $top = $this->createItem($class, 'top');
        $child = $this->createItem($class, 'child', $top);
        $grandChild = $this->createItem($class, 'grandchild', $child);
        $this->login($role);
        $csrf = $this->ajaxToken();

        foreach ([$top, $child, $grandChild] as $target) {
            $this->client->request('POST', $url . $top->getId(), [
                '_action' => 'updatePosition',
                '_token' => $csrf,
                'newParent' => $target->getId(),
            ]);
            self::assertResponseStatusCodeSame(422);
            self::assertNull($this->reload($class, $top)->getParent());
        }
    }

    /**
     * @dataProvider treeProvider
     *
     * @param class-string<Tag|Folder> $class
     */
    public function testItemCanStillBeMovedUnderAnotherBranch(string $class, string $url, string $role): void
    {
        $item = $this->createItem($class, 'movable');
        $target = $this->createItem($class, 'target');
        $this->login($role);

        $this->client->request('POST', $url . $item->getId(), [
            '_action' => 'updatePosition',
            '_token' => $this->ajaxToken(),
            'newParent' => $target->getId(),
        ]);
        self::assertResponseStatusCodeSame(206);
        self::assertSame($target->getId(), $this->reload($class, $item)->getParent()?->getId());
    }

    /**
     * @param class-string<Tag|Folder> $class
     */
    private function createItem(string $class, string $suffix, ?LeafInterface $parent = null): Tag|Folder
    {
        $name = 'cycle-' . $this->token . '-' . $suffix;
        $item = new $class();
        if ($item instanceof Tag) {
            $item->setTagName($name);
        } else {
            $item->setFolderName($name);
        }
        if (null !== $parent) {
            $item->setParent($this->em()->find($class, $parent->getId()));
        }
        $this->em()->persist($item);
        $this->em()->flush();
        $this->created[] = [$class, (int) $item->getId()];

        return $item;
    }

    /**
     * @param class-string<Tag|Folder> $class
     */
    private function reload(string $class, Tag|Folder $item): Tag|Folder
    {
        $this->em()->clear();
        $reloaded = $this->em()->find($class, $item->getId());
        self::assertInstanceOf($class, $reloaded);

        return $reloaded;
    }

    private function ajaxToken(): string
    {
        $this->client->request('GET', '/rz-admin');
        self::assertResponseIsSuccessful();
        preg_match("/ajaxToken['\"]?\s*:\s*'([^']+)'/", (string) $this->client->getResponse()->getContent(), $matches);
        self::assertArrayHasKey(1, $matches);

        return $matches[1];
    }

    private function login(string $role): void
    {
        $user = new User();
        $user->setUsername('tree-cycle-' . uniqid() . '@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        foreach (['ROLE_BACKEND_USER', $role] as $roleName) {
            $user->addRoleEntity($this->em()->getRepository(Role::class)->findOneByName($roleName));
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
