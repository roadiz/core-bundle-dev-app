<?php

declare(strict_types=1);

namespace App\Tests;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\EffectsCollectorTrait;
use App\Tests\Helper\PersonaClientTrait;
use App\Tests\Helper\ProblemJsonAssertionsTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Event\User\UserUpdatedEvent;
use RZ\Roadiz\CoreBundle\Message\PurgeReverseProxyCacheMessage;
use RZ\Roadiz\TwoFactorBundle\Entity\TwoFactorUser;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * PersonaStory fixtures (exact effective roles and chroot) and test helpers.
 */
final class PersonaTest extends ApiTestCase
{
    use PersonaClientTrait;
    use ProblemJsonAssertionsTrait;
    use EffectsCollectorTrait;
    use Factories;

    protected static ?bool $alwaysBootKernel = true;

    /** Roles every ROLE_BACKEND_USER reaches through role_hierarchy.yaml. */
    private const array BACKEND = ['ROLE_BACKEND_USER', 'ROLE_USER', 'ROLE_ACCESS_USERS_DETAIL', 'ROLE_ACCESS_PREVIEW', 'ROLE_DEFAULT'];
    private const array EDITOR = ['ROLE_ACCESS_NODES', 'ROLE_ACCESS_DOCUMENTS', 'ROLE_ACCESS_TAGS'];
    private const array USER_MANAGER = ['ROLE_ACCESS_USERS', 'ROLE_ACCESS_GROUPS'];

    /**
     * @return iterable<string, array{Persona, list<string>}>
     */
    public static function personaRolesProvider(): iterable
    {
        yield 'backend_minimal' => [Persona::BACKEND_MINIMAL, self::BACKEND];
        yield 'editor' => [Persona::EDITOR, [...self::BACKEND, ...self::EDITOR]];
        yield 'publisher' => [Persona::PUBLISHER, [...self::BACKEND, ...self::EDITOR, 'ROLE_ACCESS_NODES_STATUS']];
        yield 'deleter' => [Persona::DELETER, [
            ...self::BACKEND,
            ...self::EDITOR,
            'ROLE_ACCESS_NODES_DELETE',
            'ROLE_ACCESS_DOCUMENTS_DELETE',
            'ROLE_ACCESS_TAGS_DELETE',
        ]];
        yield 'editor_chrooted' => [Persona::EDITOR_CHROOTED, [...self::BACKEND, ...self::EDITOR]];
        yield 'user_manager' => [Persona::USER_MANAGER, [...self::BACKEND, ...self::USER_MANAGER]];
        yield 'user_manager_chrooted' => [Persona::USER_MANAGER_CHROOTED, [...self::BACKEND, ...self::USER_MANAGER, ...self::EDITOR]];
        yield 'public_user' => [Persona::PUBLIC_USER, ['ROLE_PUBLIC_USER', 'ROLE_USER', 'ROLE_DEFAULT']];
        yield 'user_2fa' => [Persona::USER_2FA, [...self::BACKEND, ...self::EDITOR]];
        yield 'user_disabled' => [Persona::USER_DISABLED, [...self::BACKEND, ...self::EDITOR]];
        yield 'user_expired' => [Persona::USER_EXPIRED, [...self::BACKEND, ...self::EDITOR]];
        yield 'credentials_expired' => [Persona::CREDENTIALS_EXPIRED, [...self::BACKEND, ...self::EDITOR]];
    }

    public function testAccountStatePersonas(): void
    {
        self::assertFalse(self::persona(Persona::USER_DISABLED)->isEnabled());
        self::assertFalse(self::persona(Persona::USER_EXPIRED)->isAccountNonExpired());
        self::assertFalse(self::persona(Persona::CREDENTIALS_EXPIRED)->isCredentialsNonExpired());
        self::assertTrue(self::persona(Persona::EDITOR)->isEnabled());
        self::assertTrue(self::persona(Persona::EDITOR)->isAccountNonExpired());
        self::assertTrue(self::persona(Persona::EDITOR)->isCredentialsNonExpired());
    }

    /**
     * @param list<string> $expectedRoles
     *
     * @dataProvider personaRolesProvider
     */
    public function testPersonaEffectiveRolesAndChroot(Persona $persona, array $expectedRoles): void
    {
        self::assertEqualsCanonicalizing($expectedRoles, $this->reachableRoles($persona));
        $this->assertChroot($persona);
    }

    public function testUser2faHasTotpEnabled(): void
    {
        $twoFactorUser = self::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(TwoFactorUser::class)
            ->findOneBy(['user' => self::persona(Persona::USER_2FA)]);

        self::assertInstanceOf(TwoFactorUser::class, $twoFactorUser);
        self::assertTrue($twoFactorUser->isTotpAuthenticationEnabled());
        self::assertSame(PersonaStory::TEST_TOTP_SECRET, $twoFactorUser->getTotpAuthenticationConfiguration()?->getSecret());
    }

    public function testAdminHasEveryAccessRoleButNotSuperadmin(): void
    {
        /** @var array<string, list<string>> $hierarchy */
        $hierarchy = self::getContainer()->getParameter('security.role_hierarchy.roles');
        $accessRoles = array_filter(
            array_merge(array_keys($hierarchy), ...array_values($hierarchy)),
            fn (string $role) => str_starts_with($role, 'ROLE_ACCESS_')
        );

        self::assertEqualsCanonicalizing(
            array_values(array_unique([...self::BACKEND, ...$accessRoles])),
            $this->reachableRoles(Persona::ADMIN)
        );
        $this->assertChroot(Persona::ADMIN);
    }

    public function testSuperadminReachesTheWholeHierarchy(): void
    {
        $reachable = $this->reachableRoles(Persona::SUPERADMIN);

        self::assertContains('ROLE_SUPERADMIN', $reachable);
        self::assertContains('ROLE_ALLOWED_TO_SWITCH', $reachable);
        $this->assertChroot(Persona::SUPERADMIN);
    }

    public function testReloadingPersonasRestoresRolesGroupsAndChroot(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $editor = self::persona(Persona::EDITOR);
        $editor->setUserRoles(['ROLE_BACKEND_USER', 'ROLE_SUPERADMIN']);
        foreach ($editor->getGroups()->toArray() as $group) {
            $group->setRoles(['ROLE_ACCESS_SETTINGS']);
        }
        self::persona(Persona::EDITOR_CHROOTED)->setChroot(null);
        self::persona(Persona::BACKEND_MINIMAL)->setEnabled(false);
        $em->flush();
        $userCount = $em->getRepository(User::class)->count([]);

        self::getContainer()->get(PersonaStory::class)->build();
        $em->clear();

        self::assertSame($userCount, $em->getRepository(User::class)->count([]));
        self::assertEqualsCanonicalizing([...self::BACKEND, ...self::EDITOR], $this->reachableRoles(Persona::EDITOR));
        $this->assertChroot(Persona::EDITOR_CHROOTED);
        self::assertTrue(self::persona(Persona::BACKEND_MINIMAL)->isEnabled());
    }

    public function testRozierSessionHelpers(): void
    {
        $client = self::createClient();
        $client->request('GET', '/rz-admin');
        self::assertResponseRedirects();

        self::loginPersona($client, Persona::BACKEND_MINIMAL);
        $client->request('GET', '/rz-admin');
        self::assertResponseIsSuccessful();

        $client = self::createClient();
        $client->loginUser(self::openIdAccount(), 'main');
        $client->request('GET', '/rz-admin');
        self::assertResponseIsSuccessful();
    }

    public function testApiJwtHelper(): void
    {
        $response = self::createClient()->request('GET', '/api/me', [
            'auth_bearer' => self::personaJwt(Persona::EDITOR),
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame(Persona::EDITOR->username(), $response->toArray()['identifier'] ?? null);
    }

    public function testProblemJsonAssertion(): void
    {
        // API Platform answers an unsupported format with a problem document.
        self::createClient()->request('GET', '/api/nodes_sources', [
            'headers' => ['Accept' => 'application/problem+json'],
        ]);

        self::assertProblemJson(406);
    }

    public function testEffectsCollectors(): void
    {
        $events = self::collectEvents(UserUpdatedEvent::class);
        $editor = self::persona(Persona::EDITOR);
        $editor->setLocale('fr' === $editor->getLocale() ? 'en' : 'fr');
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        self::assertCount(1, $events);
        self::assertSame($editor, $events[0]->getUser());

        $sent = \count(self::sentMessages());
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new PurgeReverseProxyCacheMessage(1));
        self::assertCount($sent + 1, self::sentMessages());
        self::assertInstanceOf(PurgeReverseProxyCacheMessage::class, self::sentMessages()[$sent]);
    }

    /**
     * @return list<string>
     */
    private function reachableRoles(Persona $persona): array
    {
        return self::getContainer()->get(RoleHierarchyInterface::class)->getReachableRoleNames(self::persona($persona)->getRoles());
    }

    private function assertChroot(Persona $persona): void
    {
        self::assertSame(
            \in_array($persona, [Persona::EDITOR_CHROOTED, Persona::USER_MANAGER_CHROOTED], true)
                ? PersonaStory::CHROOT_NODE_NAME
                : null,
            self::persona($persona)->getChroot()?->getNodeName()
        );
    }
}
