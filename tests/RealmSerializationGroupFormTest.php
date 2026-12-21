<?php

declare(strict_types=1);

namespace App\Tests;

use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Form\RealmType;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Realm\RealmInput;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * A realm serialization group widens API normalization context: only superadmins may set it (RealmManager refuses
 * other changes, see RealmManagerTest).
 */
final class RealmSerializationGroupFormTest extends KernelTestCase
{
    public function testRealmManagerCannotSetSerializationGroup(): void
    {
        $this->login(['ROLE_BACKEND_USER', 'ROLE_ACCESS_REALMS']);

        $realm = $this->submit(new RealmInput(), ['name' => 'Members '.uniqid(), 'serializationGroup' => 'user_security']);
        self::assertNull($realm->serializationGroup);

        $realm = $this->submit(new RealmInput(), ['name' => 'User security']);
        self::assertNull($realm->serializationGroup, 'No group derived from the name');

        $existing = new RealmInput('Premium', serializationGroup: 'premium');
        $realm = $this->submit($existing, ['name' => 'Premium', 'serializationGroup' => 'user_personal']);
        self::assertSame('premium', $realm->serializationGroup);
    }

    public function testSuperadminCanSetSerializationGroup(): void
    {
        $this->login(['ROLE_SUPERADMIN']);

        $realm = $this->submit(new RealmInput(), ['name' => 'Members '.uniqid(), 'serializationGroup' => 'members_only']);
        self::assertSame('members_only', $realm->serializationGroup);
    }

    /**
     * @param list<string> $roles
     */
    private function login(array $roles): void
    {
        $user = new User();
        $user->setUsername('realm_manager_'.uniqid());
        $tokenStorage = self::getContainer()->get(TokenStorageInterface::class);
        self::assertInstanceOf(TokenStorageInterface::class, $tokenStorage);
        $tokenStorage->setToken(new UsernamePasswordToken($user, 'main', $roles));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function submit(RealmInput $realm, array $data): RealmInput
    {
        $formFactory = self::getContainer()->get(FormFactoryInterface::class);
        self::assertInstanceOf(FormFactoryInterface::class, $formFactory);
        $form = $formFactory->create(RealmType::class, $realm, ['csrf_protection' => false]);
        $form->submit(array_merge([
            'type' => RealmInterface::TYPE_ROLE,
            'behaviour' => RealmInterface::BEHAVIOUR_NONE,
        ], $data));
        self::assertTrue($form->isSubmitted());

        return $realm;
    }
}
