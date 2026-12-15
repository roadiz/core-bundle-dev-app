<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Repository\UserRepository;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * users:duplicates lists the users whose email is the username of another user, case-insensitively, and fails.
 */
final class UsersDuplicatesCommandTest extends KernelTestCase
{
    /** @var list<int> */
    private array $created = [];

    #[\Override]
    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        foreach ($this->created as $id) {
            $user = $em->find(User::class, $id);
            if (null !== $user) {
                $em->remove($user);
            }
        }
        $em->flush();

        parent::tearDown();
    }

    public function testCrossUsernameEmailDuplicatesAreListed(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $owner = $this->createUser('dup_owner_'.$suffix, 'dup_'.$suffix.'@example.test');
        $squatter = $this->createUser('DUP_'.$suffix.'@Example.test', 'other_'.$suffix.'@example.test');
        // Own email as username is not a duplicate.
        $self = $this->createUser('self_'.$suffix.'@example.test', 'self_'.$suffix.'@example.test');

        $pairs = array_map(
            fn (array $row): array => [$row['emailUserId'], $row['usernameUserId']],
            self::getContainer()->get(UserRepository::class)->findUsernameEmailCollisions(),
        );
        self::assertContains([$owner->getId(), $squatter->getId()], $pairs);
        self::assertNotContains([$self->getId(), $self->getId()], $pairs);

        $tester = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('users:duplicates'));
        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString((string) $squatter->getUsername(), $tester->getDisplay());
    }

    private function createUser(string $username, string $email): User
    {
        $user = new User();
        $user->setUsername($username);
        $user->setEmail($email);
        $user->setPlainPassword('Some-Very-Strong-Password-42!');
        $this->em()->persist($user);
        $this->em()->flush();
        $this->created[] = (int) $user->getId();

        return $user;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
