<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\Role;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A wrong password gets the same answer whether the account is enabled or not:
 * only the right password reveals that an account is disabled.
 */
final class DisabledAccountLoginTest extends WebTestCase
{
    private const PASSWORD = 'Some-Very-Strong-Password-42!';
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


    public function testApiTokenWrongPasswordDoesNotRevealDisabledAccount(): void
    {
        $client = self::createClient();
        $enabled = $this->createUser(true);
        $disabled = $this->createUser(false);

        $enabledResponse = $this->requestApiToken($client, $enabled, 'wrong-password');
        $disabledResponse = $this->requestApiToken($client, $disabled, 'wrong-password');

        self::assertSame(401, $enabledResponse[0]);
        self::assertSame($enabledResponse, $disabledResponse);
    }

    public function testApiTokenRightPasswordIsRefusedForDisabledAccount(): void
    {
        $client = self::createClient();

        [$status, $content] = $this->requestApiToken($client, $this->createUser(false), self::PASSWORD);

        self::assertSame(401, $status);
        self::assertStringNotContainsString('token', $content);
    }

    public function testRozierLoginWrongPasswordDoesNotRevealDisabledAccount(): void
    {
        $client = self::createClient();
        $enabled = $this->createUser(true);
        $disabled = $this->createUser(false);

        $enabledError = $this->loginRozier($client, $enabled, 'wrong-password');
        $disabledError = $this->loginRozier($client, $disabled, 'wrong-password');

        self::assertNotSame('', $enabledError);
        self::assertSame($enabledError, $disabledError);
    }

    /**
     * @return array{int, string}
     */
    private function requestApiToken(KernelBrowser $client, User $user, string $password): array
    {
        $client->jsonRequest('POST', '/api/token', ['username' => $user->getUsername(), 'password' => $password]);

        return [$client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent()];
    }

    private function loginRozier(KernelBrowser $client, User $user, string $password): string
    {
        $crawler = $client->request('GET', '/rz-admin/login');
        $form = $crawler->filter('button[type=submit].uk-button-primary')->form([
            'username' => $user->getUsername(),
            'password' => $password,
        ]);
        $client->submit($form);
        $crawler = $client->followRedirect();

        return trim($crawler->filter('.uk-alert-danger')->text(''));
    }

    private function createUser(bool $enabled): User
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = new User();
        $user->setUsername('account-status-' . uniqid() . '@test.test');
        $user->setEmail($user->getUsername());
        $user->setPlainPassword(self::PASSWORD);
        foreach (['ROLE_BACKEND_USER'] as $role) {
            $user->addRoleEntity($em->getRepository(Role::class)->findOneByName($role));
        }
        $user->setEnabled($enabled);
        $em->persist($user);
        $em->flush();
        $this->created[] = [User::class, (int) $user->getId()];

        return $user;
    }
}
