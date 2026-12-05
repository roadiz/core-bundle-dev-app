<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Preview\PreviewResolverInterface;
use RZ\Roadiz\CoreBundle\Preview\User\PreviewUser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The `api` firewall trusts the roles stored in each JWT: a request is granted
 * the roles of its own token only, never those of a token sent by a previous
 * request handled by the same kernel (long-running worker).
 */
final class JwtUserIsolationTest extends WebTestCase
{
    private KernelBrowser $client;
    private ?int $userId = null;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        // Same kernel for every request, as a long-running worker.
        $this->client->disableReboot();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        if (null !== $this->userId && null !== $user = $em->find(User::class, $this->userId)) {
            $em->remove($user);
            $em->flush();
        }

        parent::tearDown();
    }

    public function testPreviewJwtAloneIsDeniedUserListing(): void
    {
        $user = $this->createUserManager();

        $this->requestUsers($this->previewJwt($user));
        self::assertResponseStatusCodeSame(403);
    }

    public function testPreviewJwtNeverGetsRolesOfAPreviousFullJwt(): void
    {
        $user = $this->createUserManager();

        $this->requestUsers($this->fullJwt($user));
        self::assertResponseIsSuccessful();

        $this->requestUsers($this->previewJwt($user));
        self::assertResponseStatusCodeSame(403, 'A preview JWT only grants the preview role, whatever token the same user sent before.');
    }

    public function testFullJwtNeverGetsRolesOfAPreviousPreviewJwt(): void
    {
        $user = $this->createUserManager();

        $this->requestUsers($this->previewJwt($user));
        self::assertResponseStatusCodeSame(403);

        $this->requestUsers($this->fullJwt($user));
        self::assertResponseIsSuccessful('A full JWT grants its own roles, whatever token the same user sent before.');
    }

    private function createUserManager(): User
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = new User();
        $user->setUsername('jwt_isolation_'.uniqid());
        $user->setEmail(uniqid().'@example.test');
        $user->setPlainPassword('Some-Very-Strong-Password-42!');
        $user->setEnabled(true);
        $user->setUserRoles(['ROLE_BACKEND_USER', 'ROLE_ACCESS_USERS']);
        $em->persist($user);
        $em->flush();
        $this->userId = (int) $user->getId();

        return $user;
    }

    private function fullJwt(User $user): string
    {
        return static::getContainer()->get(JWTTokenManagerInterface::class)->create($user);
    }

    private function previewJwt(User $user): string
    {
        $container = static::getContainer();

        // Same roles as PreviewUserProvider::createFromSecurity(): the preview role only.
        return $container->get(JWTTokenManagerInterface::class)->create(new PreviewUser(
            $user->getUserIdentifier(),
            [$container->get(PreviewResolverInterface::class)->getRequiredRole()],
        ));
    }

    private function requestUsers(string $jwt): void
    {
        $this->client->request('GET', '/api/users', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$jwt,
            'HTTP_ACCEPT' => 'application/ld+json',
        ]);
    }
}
