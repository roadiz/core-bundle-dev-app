<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\Common\Collections\ArrayCollection;
use RZ\Roadiz\CoreBundle\Entity\Realm;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * A realm without the credential its type checks would deny everyone.
 */
final class RealmCredentialValidationTest extends KernelTestCase
{
    public function testRealmRequiresTheCredentialOfItsType(): void
    {
        self::assertSame(['role'], $this->invalidPaths($this->realm(RealmInterface::TYPE_ROLE)));
        self::assertSame(['users'], $this->invalidPaths($this->realm(RealmInterface::TYPE_USER)));
        self::assertSame(['plainPassword'], $this->invalidPaths($this->realm(RealmInterface::TYPE_PLAIN_PASSWORD)));

        self::assertSame([], $this->invalidPaths($this->realm(RealmInterface::TYPE_ROLE)->setRole('ROLE_USER')));
        self::assertSame([], $this->invalidPaths($this->realm(RealmInterface::TYPE_USER)->setUsers(new ArrayCollection([new User()]))));
        self::assertSame([], $this->invalidPaths($this->realm(RealmInterface::TYPE_PLAIN_PASSWORD)->setPlainPassword('secret')));
    }

    private function realm(string $type): Realm
    {
        return (new Realm())->setName('Realm '.uniqid())->setType($type);
    }

    /**
     * @return list<string>
     */
    private function invalidPaths(Realm $realm): array
    {
        $validator = self::getContainer()->get(ValidatorInterface::class);
        self::assertInstanceOf(ValidatorInterface::class, $validator);
        $paths = [];
        foreach ($validator->validate($realm) as $violation) {
            $paths[] = $violation->getPropertyPath();
        }

        return $paths;
    }
}
