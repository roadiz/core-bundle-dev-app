<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Realm\RealmInput;
use RZ\Roadiz\CoreBundle\Realm\RealmManager;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * RealmManager votes RealmManagementVoter for an explicit actor, checks without any effect, validates realms as the
 * back-office form (held roles, superadmin-only serialization group) and never reads a password back.
 */
final class RealmManagerTest extends KernelTestCase
{
    private const array ROLES = ['ROLE_BACKEND_USER', 'ROLE_ACCESS_REALMS'];

    private string $prefix;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->prefix = 'RealmManager '.bin2hex(random_bytes(4));
    }

    #[\Override]
    protected function tearDown(): void
    {
        if (!$this->em()->isOpen()) {
            static::getContainer()->get('doctrine')->resetManager();
        }
        $this->em()->getConnection()->executeStatement('DELETE FROM realms WHERE name LIKE ?', [$this->prefix.'%']);

        parent::tearDown();
    }

    public function testActorWithoutRoleIsDenied(): void
    {
        $realm = $this->createRealm();
        $actor = $this->actor(['ROLE_BACKEND_USER']);
        foreach ([
            'create' => fn () => $this->manager()->checkCreate($actor, $this->input(' new', 'x')),
            'update' => fn () => $this->manager()->checkUpdate($actor, $realm, RealmInput::fromRealm($realm)),
            'delete' => fn () => $this->manager()->checkDelete($actor, $realm),
        ] as $label => $check) {
            try {
                $check();
                self::fail($label.' must be denied.');
            } catch (AccessDeniedException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testReadOnlyActorCanOnlyCheck(): void
    {
        $realm = $this->createRealm();
        $actor = $this->actor(self::ROLES, readOnly: true);
        $input = RealmInput::fromRealm($realm);
        $input->behaviour = RealmInterface::BEHAVIOUR_DENY;

        self::assertTrue($this->manager()->checkCreate($actor, $this->input(' new', 'x'))->isValid());
        self::assertSame(
            [sprintf('realms/%d/behaviour', $realm->getId()) => ['from' => 'none', 'to' => 'deny']],
            $this->manager()->checkUpdate($actor, $realm, $input)->changes,
        );
        foreach ([
            fn () => $this->manager()->create($actor, $this->input(' new', 'x')),
            fn () => $this->manager()->update($actor, $realm, $input),
            fn () => $this->manager()->delete($actor, $realm),
        ] as $i => $action) {
            try {
                $action();
                self::fail($i.': a read-only actor must not write.');
            } catch (ReadOnlyActorException) {
            }
        }
        self::assertSame(RealmInterface::BEHAVIOUR_NONE, $this->reload($realm)->getBehaviour());
        self::assertNull($this->findRealm($this->prefix.' new'));
    }

    public function testPasswordIsWriteOnly(): void
    {
        $actor = $this->actor(self::ROLES);
        $input = $this->input();
        $input->plainPassword = 'first secret';
        $check = $this->manager()->checkCreate($actor, $input);
        self::assertSame(['from' => null, 'to' => null], $check->changes['realms/new/plainPassword']);
        self::assertStringNotContainsString('secret', json_encode($check->changes, \JSON_THROW_ON_ERROR));

        $realm = $this->manager()->create($actor, $input);
        $hash = (string) $this->reload($realm)->getPlainPassword();
        self::assertTrue(password_verify('first secret', $hash));
        self::assertNull(RealmInput::fromRealm($realm)->plainPassword);

        // No password, or an empty one, keeps the stored hash.
        $realm = $this->reload($realm);
        foreach ([null, ''] as $password) {
            $input = RealmInput::fromRealm($realm);
            $input->name = $realm->getName().' renamed';
            $input->plainPassword = $password;
            self::assertArrayNotHasKey(sprintf('realms/%d/plainPassword', $realm->getId()), $this->manager()->checkUpdate($actor, $realm, $input)->changes);
            $realm = $this->manager()->update($actor, $realm, $input);
            self::assertSame($hash, $this->reload($realm)->getPlainPassword());
            $realm = $this->reload($realm);
        }

        // A given password is a change, equal to the stored one or not.
        $input = RealmInput::fromRealm($realm);
        $input->plainPassword = 'first secret';
        self::assertSame([sprintf('realms/%d/plainPassword', $realm->getId()) => ['from' => null, 'to' => null]], $this->manager()->checkUpdate($actor, $realm, $input)->changes);
        $input->plainPassword = 'second secret';
        $this->manager()->update($actor, $realm, $input);
        self::assertTrue(password_verify('second secret', (string) $this->reload($realm)->getPlainPassword()));

        // A password realm needs a password.
        $check = $this->manager()->checkCreate($actor, $this->input(' empty'));
        self::assertSame(['plainPassword'], self::paths($check->violations));
    }

    public function testValuesAreValidatedAsTheForm(): void
    {
        $actor = $this->actor(self::ROLES);
        $this->createRealm();
        foreach ([
            'used name' => [new RealmInput($this->prefix, RealmInterface::TYPE_ROLE, role: 'ROLE_ACCESS_REALMS'), 'name'],
            'blank name' => [new RealmInput('', RealmInterface::TYPE_ROLE, role: 'ROLE_ACCESS_REALMS'), 'name'],
            'unknown type' => [new RealmInput($this->prefix.' x', 'magic'), 'type'],
            'unknown behaviour' => [new RealmInput($this->prefix.' x', RealmInterface::TYPE_ROLE, 'open', role: 'ROLE_ACCESS_REALMS'), 'behaviour'],
            'no role' => [new RealmInput($this->prefix.' x', RealmInterface::TYPE_ROLE), 'role'],
            'no user' => [new RealmInput($this->prefix.' x', RealmInterface::TYPE_USER), 'users'],
        ] as $label => [$input, $path]) {
            self::assertContains($path, self::paths($this->manager()->checkCreate($actor, $input)->violations), $label);
            try {
                $this->manager()->create($actor, $input);
                self::fail($label.' must be refused.');
            } catch (ValidationFailedException) {
            }
        }

        $user = $this->em()->getRepository(User::class)->findOneBy([]);
        self::assertInstanceOf(User::class, $user);
        $input = new RealmInput($this->prefix.' users', RealmInterface::TYPE_USER, users: new ArrayCollection([$user]));
        $check = $this->manager()->checkCreate($actor, $input);
        self::assertTrue($check->isValid());
        self::assertSame([$user->getId()], $check->changes['realms/new/users']['to']);

        // A stored value predating a constraint is only validated when it changes.
        $realm = $this->manager()->create(Actor::system(), $this->input(' stored', 'secret'));
        $this->em()->getConnection()->executeStatement('UPDATE realms SET name = ? WHERE id = ?', [$this->prefix.' old-name', $realm->getId()]);
        $realm = $this->reload($realm);
        $input = RealmInput::fromRealm($realm);
        $input->behaviour = RealmInterface::BEHAVIOUR_DENY;
        self::assertTrue($this->manager()->checkUpdate($actor, $realm, $input)->isValid());
        $input->name = $this->prefix.' new-name';
        self::assertSame(['name'], self::paths($this->manager()->checkUpdate($actor, $realm, $input)->violations));
    }

    /**
     * As the back-office role list: only a role the editor holds may be set, an unheld stored role is kept.
     */
    public function testRoleMustBeHeld(): void
    {
        $actor = $this->actor(self::ROLES);
        foreach (['ROLE_SUPERADMIN', 'ROLE_UNKNOWN'] as $role) {
            $check = $this->manager()->checkCreate($actor, new RealmInput($this->prefix.' role', RealmInterface::TYPE_ROLE, role: $role));
            self::assertSame(['role'], self::paths($check->violations), $role);
        }
        self::assertTrue($this->manager()->checkCreate($actor, new RealmInput($this->prefix.' role', RealmInterface::TYPE_ROLE, role: 'ROLE_ACCESS_REALMS'))->isValid());

        $realm = $this->manager()->create(Actor::system(), new RealmInput($this->prefix.' admins', RealmInterface::TYPE_ROLE, role: 'ROLE_SUPERADMIN'));
        $input = RealmInput::fromRealm($realm);
        $input->name = $this->prefix.' admins renamed';
        $this->manager()->update($actor, $realm, $input);
        self::assertSame('ROLE_SUPERADMIN', $this->reload($realm)->getRole());
    }

    /**
     * A serialization group widens the API normalization context: superadmins only, and never derived from the name.
     */
    public function testSerializationGroupIsSuperadminOnly(): void
    {
        $actor = $this->actor(self::ROLES);
        $input = $this->input('', 'pass');
        $input->serializationGroup = 'members_only';
        self::assertSame(['serializationGroup'], self::paths($this->manager()->checkCreate($actor, $input)->violations));

        $realm = $this->reload($this->manager()->create($actor, $this->input('', 'pass')));
        self::assertNull($realm->getSerializationGroup());

        $superadmin = $this->actor(['ROLE_BACKEND_USER', 'ROLE_SUPERADMIN']);
        $input = RealmInput::fromRealm($realm);
        $input->serializationGroup = 'Members Only '.$realm->getId();
        $realm = $this->manager()->update($superadmin, $realm, $input);
        self::assertSame('members_only_'.$realm->getId(), $this->reload($realm)->getSerializationGroup());

        // Kept by a realm manager, used groups refused.
        $realm = $this->reload($realm);
        $input = RealmInput::fromRealm($realm);
        $input->behaviour = RealmInterface::BEHAVIOUR_DENY;
        self::assertTrue($this->manager()->checkUpdate($actor, $realm, $input)->isValid());
        $input = $this->input(' other', 'pass');
        $input->serializationGroup = 'members_only_'.$realm->getId();
        self::assertSame(['serializationGroup'], self::paths($this->manager()->checkCreate($superadmin, $input)->violations));
    }

    public function testDeleteWarnsAboutItsNodes(): void
    {
        $actor = $this->actor(self::ROLES);
        $realm = $this->createRealm();
        self::assertSame([], $this->manager()->checkDelete($actor, $realm)->warnings);

        $node = $this->em()->getRepository(Node::class)->findOneBy([]);
        self::assertInstanceOf(Node::class, $node);
        $this->em()->persist((new RealmNode())->setNode($node)->setRealm($realm)->setInheritanceType(RealmInterface::INHERITANCE_NONE));
        $this->em()->flush();

        $realm = $this->reload($realm);
        $check = $this->manager()->checkDelete($actor, $realm);
        self::assertSame([sprintf('realms/%d/name', $realm->getId()) => ['from' => $realm->getName(), 'to' => null]], $check->changes);
        self::assertCount(1, $check->warnings);

        $id = $realm->getId();
        $this->manager()->delete($actor, $realm);
        self::assertNull($this->findRealm($this->prefix));
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM realms_nodes WHERE realm_id = ?', [$id]));
    }

    private function input(string $suffix = '', ?string $password = null): RealmInput
    {
        return new RealmInput($this->prefix.$suffix, plainPassword: $password ?? '');
    }

    private function createRealm(): Realm
    {
        return $this->manager()->create(Actor::system(), $this->input('', 'secret'));
    }

    private function findRealm(string $name): ?Realm
    {
        $this->em()->clear();

        return $this->em()->getRepository(Realm::class)->findOneBy(['name' => $name]);
    }

    private function reload(Realm $realm): Realm
    {
        $this->em()->clear();
        $stored = $this->em()->find(Realm::class, $realm->getId());
        self::assertInstanceOf(Realm::class, $stored);

        return $stored;
    }

    /**
     * @return list<string>
     */
    private static function paths(iterable $violations): array
    {
        $paths = [];
        foreach ($violations as $violation) {
            $paths[] = $violation->getPropertyPath();
        }

        return $paths;
    }

    /**
     * @param list<string> $roles
     */
    private function actor(array $roles, bool $readOnly = false): Actor
    {
        $user = new User();
        $user->setUsername('realm-manager-'.uniqid().'@test.test');
        $user->setUserRoles($roles);
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
        if ($readOnly) {
            $token->setAttribute(Actor::READ_ONLY_ATTRIBUTE, true);
        }

        return Actor::fromToken($token);
    }

    private function manager(): RealmManager
    {
        return static::getContainer()->get(RealmManager::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
