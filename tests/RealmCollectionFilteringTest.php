<?php

declare(strict_types=1);

namespace App\Tests;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use ApiPlatform\Symfony\Bundle\Test\Client;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Enum\NodeStatus;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Node\UniqueNodeGenerator;
use RZ\Roadiz\CoreBundle\Preview\PreviewResolverInterface;
use RZ\Roadiz\CoreBundle\Preview\User\PreviewUser;
use RZ\Roadiz\CoreBundle\Repository\TranslationRepository;

/**
 * Realm filtering of API collections must reflect the credentials of each
 * request: the submitted realm password, the token roles and the exact user
 * identifier. Successive requests must not influence each other.
 */
final class RealmCollectionFilteringTest extends ApiTestCase
{
    protected static ?bool $alwaysBootKernel = true;

    private const string REALM_PASSWORD = 'realm-secret';
    private const string REALM_ROLE = 'ROLE_REALM_FILTERING_TEST';

    public function testPasswordRealmIsEvaluatedForEachAnonymousRequest(): void
    {
        $article = $this->createRealmArticle(RealmInterface::TYPE_PLAIN_PASSWORD);
        $client = static::createClient();

        self::assertSame(1, $this->countArticle($client, $article, ['password' => self::REALM_PASSWORD]));
        self::assertSame(0, $this->countArticle($client, $article));
    }

    public function testPasswordRealmIsEvaluatedForEachAnonymousRequestReverseOrder(): void
    {
        $article = $this->createRealmArticle(RealmInterface::TYPE_PLAIN_PASSWORD);
        $client = static::createClient();

        self::assertSame(0, $this->countArticle($client, $article));
        self::assertSame(1, $this->countArticle($client, $article, ['password' => self::REALM_PASSWORD]));
    }

    public function testPreviewTokenDoesNotAffectFullTokenOfSameUser(): void
    {
        $article = $this->createRealmArticle(RealmInterface::TYPE_ROLE);
        $user = $this->createUser('realm-preview-'.uniqid().'@test.test', [self::REALM_ROLE]);
        $client = static::createClient();
        $jwtManager = static::getContainer()->get(JWTTokenManagerInterface::class);
        $previewRole = static::getContainer()->get(PreviewResolverInterface::class)->getRequiredRole();

        $previewJwt = $jwtManager->create(new PreviewUser($user->getUserIdentifier(), [$previewRole]));
        $fullJwt = $jwtManager->create($user);

        self::assertSame(0, $this->countArticle($client, $article, [], $previewJwt));
        self::assertSame(1, $this->countArticle($client, $article, [], $fullJwt));
    }

    public function testRoleChangeIsTakenIntoAccountImmediately(): void
    {
        $article = $this->createRealmArticle(RealmInterface::TYPE_ROLE);
        $user = $this->createUser('realm-role-'.uniqid().'@test.test', ['ROLE_USER']);
        $client = static::createClient();
        $jwtManager = static::getContainer()->get(JWTTokenManagerInterface::class);

        self::assertSame(0, $this->countArticle($client, $article, [], $jwtManager->create($user)));

        // The client reboots the kernel between requests: reload the user from the current entity manager.
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = $em->find(User::class, $user->getId()) ?? $this->fail('User is missing.');
        $user->setUserRoles(['ROLE_USER', self::REALM_ROLE]);
        $em->flush();

        self::assertSame(1, $this->countArticle($client, $article, [], $jwtManager->create($user)));
    }

    public function testUserRealmDistinguishesIdentifiersWithSameSlug(): void
    {
        $suffix = uniqid();
        $grantedUser = $this->createUser('a.b.'.$suffix.'@x.test', ['ROLE_USER']);
        $otherUser = $this->createUser('a-b-'.$suffix.'@x.test', ['ROLE_USER']);
        $article = $this->createRealmArticle(RealmInterface::TYPE_USER, $grantedUser);
        $client = static::createClient();
        $jwtManager = static::getContainer()->get(JWTTokenManagerInterface::class);

        self::assertSame(1, $this->countArticle($client, $article, [], $jwtManager->create($grantedUser)));
        self::assertSame(0, $this->countArticle($client, $article, [], $jwtManager->create($otherUser)));
    }

    /**
     * Creates a published Article node protected by a DENY-behaviour realm of the given type.
     */
    private function createRealmArticle(string $realmType, ?User $realmUser = null): NodesSources
    {
        $container = static::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $articleType = $container->get(NodeTypes::class)->get('Article');
        $translation = $container->get(TranslationRepository::class)->findDefault();
        if (null === $articleType || null === $translation) {
            $this->fail('Article node type or default translation is missing.');
        }

        $article = $container->get(UniqueNodeGenerator::class)->generate(
            nodeType: $articleType,
            translation: $translation,
        );
        $article->getNode()->setStatus(NodeStatus::PUBLISHED);

        $realm = new Realm();
        $realm->setName('realm-filtering-'.uniqid());
        $realm->setType($realmType);
        $realm->setBehaviour(RealmInterface::BEHAVIOUR_DENY);
        match ($realmType) {
            RealmInterface::TYPE_PLAIN_PASSWORD => $realm->setPlainPassword(self::REALM_PASSWORD),
            RealmInterface::TYPE_ROLE => $realm->setRole(self::REALM_ROLE),
            RealmInterface::TYPE_USER => $realm->setUsers(new ArrayCollection(null !== $realmUser ? [$realmUser] : [])),
        };
        $em->persist($realm);

        $realmNode = new RealmNode();
        $realmNode->setNode($article->getNode());
        $realmNode->setRealm($realm);
        $realmNode->setInheritanceType(RealmInterface::INHERITANCE_ROOT);
        $em->persist($realmNode);
        $em->flush();

        // Start from an empty application cache so only the requests below are involved.
        $container->get('cache.app')->clear();

        return $article;
    }

    /**
     * @param array<string> $roles
     */
    private function createUser(string $username, array $roles): User
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = new User();
        $user->setUsername($username);
        $user->setEmail($username);
        $user->setPassword('not-used');
        $user->setUserRoles($roles);
        $user->setEnabled(true);
        $em->persist($user);
        $em->flush();

        return $user;
    }

    /**
     * @param array<string, string> $query
     */
    private function countArticle(Client $client, NodesSources $article, array $query = [], ?string $jwt = null): int
    {
        $response = $client->request('GET', '/api/nodes_sources', [
            'query' => ['title' => $article->getTitle(), ...$query],
            'headers' => null !== $jwt ? ['Authorization' => 'Bearer '.$jwt] : [],
        ]);
        self::assertResponseIsSuccessful();

        return $response->toArray(false)['hydra:totalItems'] ?? -1;
    }
}
