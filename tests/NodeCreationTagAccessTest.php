<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\NodesTags;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Creating a node already tagged from the back-office requires the tags role.
 * Programmatic generation (fixtures, project code) stays unrestricted.
 */
final class NodeCreationTagAccessTest extends WebTestCase
{
    public function testCreationWithTagIsDeniedWithoutTagsRole(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $tag = $this->createTag();
        $client->loginUser($this->createUser(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']), 'main');

        $this->requestCreation($client, $tag);

        self::assertNotSame(201, $client->getResponse()->getStatusCode());
        self::assertSame(0, $this->countTaggedNodes($tag));
    }

    public function testCreationWithTagIsAllowedWithTagsRole(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $tag = $this->createTag();
        $client->loginUser($this->createUser(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_TAGS']), 'main');

        $this->requestCreation($client, $tag);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(1, $this->countTaggedNodes($tag));
    }

    public function testGenerateWithTagWithoutTokenTagsNode(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $tag = $this->createTag();
        $nodeType = $container->get(NodeTypes::class)->get('Page');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($nodeType);
        self::assertNotNull($translation);

        $source = $container->get(UniqueNodeGenerator::class)->generate($nodeType, $translation, null, $tag);

        self::assertNotNull($source->getNode()->getId());
        self::assertSame(1, $this->countTaggedNodes($tag));
    }

    private function requestCreation(KernelBrowser $client, Tag $tag): void
    {
        $translation = self::getContainer()->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($translation);

        $client->request('POST', '/rz-admin/ajax/nodes/add', [
            '_action' => 'quickAddNode',
            '_token' => $this->extractAjaxToken($client),
            'nodeTypeName' => 'Page',
            'translationId' => $translation->getId(),
            'tagId' => $tag->getId(),
        ]);
    }

    private function countTaggedNodes(Tag $tag): int
    {
        return $this->em()->getRepository(NodesTags::class)->count(['tag' => $tag]);
    }

    private function createTag(): Tag
    {
        $tag = new Tag();
        $tag->setTagName('creation-tag-'.uniqid());
        $this->em()->persist($tag);
        $this->em()->flush();

        return $tag;
    }

    /**
     * @param array<string> $roles
     */
    private function createUser(array $roles): User
    {
        $user = new User();
        $user->setUsername('node-tag-'.uniqid().'@test.test');
        $user->setEmail($user->getUsername());
        $user->setPassword('not-used');
        foreach ($roles as $role) {
            $user->addRoleEntity($this->em()->getRepository(Role::class)->findOneByName($role));
        }
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function extractAjaxToken(KernelBrowser $client): string
    {
        $client->request('GET', '/rz-admin');
        preg_match("/ajaxToken['\"]?\s*:\s*'([^']+)'/", (string) $client->getResponse()->getContent(), $matches);
        self::assertArrayHasKey(1, $matches, 'ajaxToken must be present in the rendered dashboard');

        return $matches[1];
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
