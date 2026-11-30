<?php

declare(strict_types=1);

namespace App\Tests;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use ApiPlatform\Symfony\Bundle\Test\Client;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\NodesTags;
use RZ\Roadiz\CoreBundle\Entity\Tag;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Creating a node already tagged from the back-office requires the tags role.
 * Programmatic generation (fixtures, project code) stays unrestricted.
 */
final class NodeCreationTagAccessTest extends ApiTestCase
{
    protected static ?bool $alwaysBootKernel = true;

    public function testCreationWithTagIsDeniedWithoutTagsRole(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $tag = $this->createTag();
        $client->loginUser($this->createUser(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES']), 'main');

        $response = $this->requestCreation($client, $tag);

        self::assertNotSame(201, $response->getStatusCode());
        self::assertSame(0, $this->countTaggedNodes($tag));
    }

    public function testCreationWithTagIsAllowedWithTagsRole(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $tag = $this->createTag();
        $client->loginUser($this->createUser(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES', 'ROLE_ACCESS_TAGS']), 'main');

        $response = $this->requestCreation($client, $tag);

        self::assertSame(201, $response->getStatusCode());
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

    private function requestCreation(Client $client, Tag $tag): ResponseInterface
    {
        $translation = self::getContainer()->get(TranslationRepository::class)->findDefault();
        self::assertNotNull($translation);

        return $client->request('POST', '/rz-admin/nodes/create', [
            'headers' => ['Accept' => 'application/json'],
            'json' => [
                'csrfToken' => $this->extractAjaxToken($client),
                'nodeTypeName' => 'Page',
                'parentNodeId' => null,
                'translationId' => $translation->getId(),
                'tagId' => $tag->getId(),
            ],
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
        $user->setUserRoles($roles);
        $user->setEnabled(true);
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function extractAjaxToken(Client $client): string
    {
        $dashboard = $client->request('GET', '/rz-admin');
        preg_match("/ajaxToken['\"]?\s*:\s*'([^']+)'/", $dashboard->getContent(false), $matches);
        self::assertArrayHasKey(1, $matches, 'ajaxToken must be present in the rendered dashboard');

        return $matches[1];
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
