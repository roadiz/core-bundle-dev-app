<?php

declare(strict_types=1);

namespace App\Tests;

use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Form\RealmType;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Realm\RealmInput;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * A realm editor must be able to save a role-based realm whose role they do not hold,
 * without being able to grant such a role.
 */
final class RealmRoleFormTest extends KernelTestCase
{
    protected function setUp(): void
    {
        $user = (new User())->setUsername('realm_editor_'.uniqid());
        $tokenStorage = self::getContainer()->get(TokenStorageInterface::class);
        self::assertInstanceOf(TokenStorageInterface::class, $tokenStorage);
        $tokenStorage->setToken(new UsernamePasswordToken($user, 'main', ['ROLE_BACKEND_USER', 'ROLE_ACCESS_REALMS']));
    }

    public function testUnheldRoleIsKeptOnEdit(): void
    {
        $realm = $this->roleRealm('ROLE_SUPERADMIN');
        $form = $this->submit($realm, ['name' => 'Renamed '.uniqid()]);

        self::assertTrue($form->get('role')->isDisabled());
        self::assertTrue($form->isValid(), (string) $form->getErrors(true));
        self::assertSame('ROLE_SUPERADMIN', $realm->role);
    }

    public function testUnheldRoleCannotBeChanged(): void
    {
        $realm = $this->roleRealm('ROLE_SUPERADMIN');
        $this->submit($realm, ['name' => $realm->name, 'role' => 'ROLE_ACCESS_REALMS']);

        self::assertSame('ROLE_SUPERADMIN', $realm->role);
    }

    public function testUnheldRoleCannotBeGranted(): void
    {
        $realm = $this->roleRealm('ROLE_ACCESS_REALMS');
        $form = $this->submit($realm, ['name' => $realm->name, 'role' => 'ROLE_SUPERADMIN']);
        self::assertFalse($form->get('role')->isDisabled());
        self::assertFalse($form->isValid());
        self::assertNotSame('ROLE_SUPERADMIN', $realm->role);

        $realm = new RealmInput(type: RealmInterface::TYPE_ROLE);
        $form = $this->submit($realm, ['name' => 'Realm '.uniqid(), 'role' => 'ROLE_SUPERADMIN']);
        self::assertFalse($form->isValid());
        self::assertNull($realm->role);
    }

    private function roleRealm(string $role): RealmInput
    {
        return new RealmInput('Realm '.uniqid(), RealmInterface::TYPE_ROLE, role: $role);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function submit(RealmInput $realm, array $data): FormInterface
    {
        $formFactory = self::getContainer()->get(FormFactoryInterface::class);
        self::assertInstanceOf(FormFactoryInterface::class, $formFactory);
        $form = $formFactory->create(RealmType::class, $realm, ['csrf_protection' => false]);
        $form->submit(array_merge([
            'type' => RealmInterface::TYPE_ROLE,
            'behaviour' => RealmInterface::BEHAVIOUR_NONE,
        ], $data));

        return $form;
    }
}
