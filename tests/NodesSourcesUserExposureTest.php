<?php

declare(strict_types=1);

namespace App\Tests;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Entity\PositionedPageUser;
use App\GeneratedEntity\NSPage;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * Users referenced by node-source fields are public content: their back-office
 * details (avatar URL, groups, back-office locale, API IRI) are not exposed, whatever the project
 * nodes_sources.yml groups. Groups the project adds on purpose (human, user_personal) are kept.
 */
final class NodesSourcesUserExposureTest extends ApiTestCase
{
    protected static ?bool $alwaysBootKernel = true;

    private const HIDDEN_KEYS = ['pictureUrl', 'groupNames', 'locale', '@id'];
    /** @var list<array{class-string, int}> */
    private array $created = [];

    protected function tearDown(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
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


    public function testNodesSourcesCollectionHidesUserDetails(): void
    {
        $page = $this->createPageWithUsers();

        $response = self::createClient()->request('GET', '/api/nodes_sources', ['query' => ['title' => $page->getTitle()]]);

        self::assertResponseIsSuccessful();
        $member = $response->toArray(false)['hydra:member'][0] ?? null;
        self::assertIsArray($member);
        self::assertIsArray($member['mainUser'] ?? null);
        self::assertSame('User', $member['mainUser']['@type'] ?? null);
        $this->assertNoHiddenKey($member['mainUser']);
        self::assertCount(1, $member['users'] ?? []);
        $this->assertNoHiddenKey($member['users'][0]);
    }

    public function testPageItemDoesNotExposeUserIri(): void
    {
        $page = $this->createPageWithUsers();

        $response = self::createClient()->request('GET', '/api/pages/' . $page->getId());

        self::assertResponseIsSuccessful();
        $data = $response->toArray(false);
        self::assertArrayHasKey('title', $data);
        self::assertStringNotContainsString('/api/users/', json_encode($data, \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR));
    }

    public function testGroupsAddedByProjectAreKept(): void
    {
        $page = $this->createPageWithUsers();

        $data = self::getContainer()->get(SerializerInterface::class)->normalize($page, 'jsonld', [
            'groups' => ['nodes_sources_base', 'nodes_sources_default', 'user', 'human'],
        ]);

        self::assertIsArray($data['mainUser'] ?? null);
        self::assertSame('Jane', $data['mainUser']['firstName'] ?? null);
        $this->assertNoHiddenKey($data['mainUser']);
    }

    private function assertNoHiddenKey(array $user): void
    {
        foreach (self::HIDDEN_KEYS as $key) {
            self::assertArrayNotHasKey($key, $user);
        }
    }

    private function createPageWithUsers(): NSPage
    {
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        $group = new Group();
        $group->setName('exposure-group-' . uniqid());
        $em->persist($group);

        $user = new User();
        $user->setUsername('exposure-' . uniqid() . '@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        $user->setFirstName('Jane');
        $user->setPictureUrl('https://www.gravatar.com/avatar/' . md5($user->getEmail()));
        $user->addGroup($group);
        $em->persist($user);

        $page = $container->get(UniqueNodeGenerator::class)->generate($nodeType, $translation);
        self::assertInstanceOf(NSPage::class, $page);
        $page->setPublishedAt(new \DateTime('-1 day'));
        $page->getNode()->setStatus(Node::PUBLISHED);
        $page->setMainUser($user);

        $positioned = new PositionedPageUser();
        $positioned->setNodeSource($page);
        $positioned->setUser($user);
        $positioned->setPosition(1);
        $page->getUsersProxy()->add($positioned);
        $em->persist($positioned);
        $em->flush();
        $this->created[] = [Group::class, (int) $group->getId()];
        $this->created[] = [User::class, (int) $user->getId()];
        $this->created[] = [Node::class, (int) $page->getNode()->getId()];
        $em->clear();

        $reloaded = $em->find(NSPage::class, $page->getId());
        self::assertInstanceOf(NSPage::class, $reloaded);

        return $reloaded;
    }
}
