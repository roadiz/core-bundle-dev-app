<?php

declare(strict_types=1);

namespace App\Story;

use Doctrine\ORM\EntityManagerInterface;
use OTPHP\TOTP;
use RZ\Roadiz\CoreBundle\Entity\Group;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\TwoFactorBundle\Entity\TwoFactorUser;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Zenstruck\Foundry\Story;

/**
 * Back-office personas with exact roles, in dedicated groups.
 *
 * Upsert: `make fixtures` keeps users and groups in dev, so roles, groups and
 * chroot are re-applied on every load. Passwords are only set on creation:
 * a fixed one in the test environment, a random undisclosed one elsewhere
 * (reset it with `users:password` if you need to log in as a persona).
 */
final class PersonaStory extends Story
{
    public const string TEST_PASSWORD = 'persona-test-password';
    /** TOTP secret (base32) of the `user_2fa` persona, in the test environment only. */
    public const string TEST_TOTP_SECRET = 'JBSWY3DPEHPK3PXP';
    /** Node name of the "Page level 2" page of PageHierarchyStory. */
    public const string CHROOT_NODE_NAME = 'page-level-2';

    private const array GROUP_ROLES = [
        'editor' => ['ROLE_ACCESS_NODES', 'ROLE_ACCESS_DOCUMENTS', 'ROLE_ACCESS_TAGS'],
        'publisher' => ['ROLE_ACCESS_NODES_STATUS'],
        'deleter' => ['ROLE_ACCESS_NODES_DELETE', 'ROLE_ACCESS_DOCUMENTS_DELETE', 'ROLE_ACCESS_TAGS_DELETE'],
        'user_manager' => ['ROLE_ACCESS_USERS', 'ROLE_ACCESS_GROUPS'],
    ];

    /**
     * @param array<string, list<string>> $roleHierarchy
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
        #[Autowire('%security.role_hierarchy.roles%')]
        private readonly array $roleHierarchy,
    ) {
    }

    #[\Override]
    public function build(): void
    {
        $groups = [];
        foreach ([...self::GROUP_ROLES, 'admin' => $this->allAccessRoles()] as $name => $roles) {
            $groups[$name] = $this->upsertGroup('Persona '.$name, $roles);
        }

        $chroot = $this->entityManager->getRepository(Node::class)->findOneBy(['nodeName' => self::CHROOT_NODE_NAME])
            ?? throw new \RuntimeException('PersonaStory needs PageHierarchyStory to be loaded first.');

        foreach (Persona::cases() as $persona) {
            $user = $this->entityManager->getRepository(User::class)->findOneBy(['username' => $persona->username()])
                ?? $this->createUser($persona);

            $user->setUserRoles(match ($persona) {
                Persona::SUPERADMIN => ['ROLE_BACKEND_USER', 'ROLE_SUPERADMIN'],
                Persona::PUBLIC_USER => ['ROLE_PUBLIC_USER'],
                default => ['ROLE_BACKEND_USER'],
            });
            foreach ($user->getGroups()->toArray() as $group) {
                $user->removeGroup($group);
            }
            foreach ($this->groupNames($persona) as $name) {
                $user->addGroup($groups[$name]);
            }
            $user->setChroot($persona->isChrooted() ? $chroot : null);
            $user->setEnabled(Persona::USER_DISABLED !== $persona);
            $user->setExpiresAt(Persona::USER_EXPIRED === $persona ? new \DateTime('2000-01-01') : null);
            $user->setCredentialsExpiresAt(Persona::CREDENTIALS_EXPIRED === $persona ? new \DateTime('2000-01-01') : null);
            if (Persona::USER_2FA === $persona) {
                $this->upsertTwoFactor($user);
            }

            $this->addState($persona->value, $user);
        }

        $this->entityManager->flush();
    }

    /**
     * @return list<string>
     */
    private function groupNames(Persona $persona): array
    {
        return match ($persona) {
            Persona::BACKEND_MINIMAL, Persona::SUPERADMIN, Persona::PUBLIC_USER => [],
            Persona::EDITOR, Persona::EDITOR_CHROOTED, Persona::USER_2FA,
            Persona::USER_DISABLED, Persona::USER_EXPIRED, Persona::CREDENTIALS_EXPIRED => ['editor'],
            Persona::PUBLISHER => ['editor', 'publisher'],
            Persona::DELETER => ['editor', 'deleter'],
            Persona::USER_MANAGER => ['user_manager'],
            Persona::USER_MANAGER_CHROOTED => ['user_manager', 'editor'],
            Persona::ADMIN => ['admin'],
        };
    }

    /**
     * Every ROLE_ACCESS_* role of the role hierarchy, never ROLE_SUPERADMIN.
     *
     * @return list<string>
     */
    private function allAccessRoles(): array
    {
        $roles = array_merge(array_keys($this->roleHierarchy), ...array_values($this->roleHierarchy));

        return array_values(array_unique(array_filter(
            $roles,
            fn (string $role) => str_starts_with($role, 'ROLE_ACCESS_')
        )));
    }

    /**
     * @param list<string> $roles
     */
    private function upsertGroup(string $name, array $roles): Group
    {
        $group = $this->entityManager->getRepository(Group::class)->findOneBy(['name' => $name])
            ?? (new Group())->setName($name);
        $group->setRoles($roles);
        $this->entityManager->persist($group);

        return $group;
    }

    /**
     * TOTP enabled on every load; the secret is only set on creation (fixed in test, random and
     * undisclosed elsewhere).
     */
    private function upsertTwoFactor(User $user): void
    {
        $twoFactorUser = $this->entityManager->getRepository(TwoFactorUser::class)->findOneBy(['user' => $user]);
        if (null === $twoFactorUser) {
            if (null === $user->getId()) {
                // TwoFactorUser is identified by its user: the user needs an id first.
                $this->entityManager->flush();
            }
            $twoFactorUser = new TwoFactorUser();
            $twoFactorUser->setUser($user);
            $twoFactorUser->setSecret('test' === $this->environment ? self::TEST_TOTP_SECRET : TOTP::generate()->getSecret());
            $this->entityManager->persist($twoFactorUser);
        }
        $twoFactorUser->setActivatedAt($twoFactorUser->getActivatedAt() ?? new \DateTime());
    }

    private function createUser(Persona $persona): User
    {
        $user = new User();
        $user->setUsername($persona->username());
        $user->setEmail($persona->username().'@example.test');
        $user->setPlainPassword('test' === $this->environment ? self::TEST_PASSWORD : bin2hex(random_bytes(24)));
        $this->entityManager->persist($user);

        return $user;
    }
}
