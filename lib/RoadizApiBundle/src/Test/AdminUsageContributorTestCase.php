<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Test;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Admin\Usage\AdminUsageContributorInterface;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/**
 * Security contract of a usage contributor, for the contributors of Roadiz and of projects:
 * an actor who may not read the usages of the group gets no item and a zero total (hidden items
 * are never counted), and a page is a slice of the readable items whose total ignores the
 * pagination.
 *
 * Each test runs in a rolled back transaction: createSubject() may persist its usages. Requires
 * phpunit/phpunit in the dev dependencies of the bundle or project, and a test kernel with the
 * administration surface enabled.
 */
abstract class AdminUsageContributorTestCase extends KernelTestCase
{
    abstract protected function getContributor(): AdminUsageContributorInterface;

    /**
     * A subject with at least two usages in the group readable by getPrivilegedUser().
     */
    abstract protected function createSubject(): object;

    /**
     * An actor who may read none of the usages of the group (missing role, chroot elsewhere…).
     */
    abstract protected function getUnprivilegedUser(): User;

    abstract protected function getPrivilegedUser(): User;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->getEntityManager()->getConnection()->beginTransaction();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    public function testSupportsTheSubject(): void
    {
        self::assertTrue($this->getContributor()->supports($this->subject()));
    }

    public function testUnprivilegedActorGetsNothing(): void
    {
        $subject = $this->subject();
        $this->authenticate($this->getUnprivilegedUser());

        self::assertSame([[], 0], $this->getContributor()->getUsage($subject, 0, 100));
    }

    public function testPageIsASliceOfTheReadableItems(): void
    {
        $subject = $this->subject();
        $this->authenticate($this->getPrivilegedUser());

        [$items, $total] = $this->getContributor()->getUsage($subject, 0, 100);
        self::assertGreaterThanOrEqual(2, $total);
        self::assertCount($total, $items);
        self::assertSame([[$items[1]], $total], $this->getContributor()->getUsage($subject, 1, 1));
        self::assertSame([[], $total], $this->getContributor()->getUsage($subject, $total, 10));
    }

    /**
     * Sets a personal token of the api_admin firewall for the user.
     */
    protected function authenticate(User $user): void
    {
        $token = new PostAuthenticationToken($user, AdminAuthentication::FIREWALL, $user->getRoles());
        $token->setAttribute(AdminAuthentication::TOKEN_ID, 1);
        $tokenStorage = static::getContainer()->get('security.token_storage');
        self::assertInstanceOf(TokenStorageInterface::class, $tokenStorage);
        $tokenStorage->setToken($token);
    }

    /**
     * The subject reloaded from a cleared entity manager, as a request would see it.
     */
    protected function subject(): object
    {
        $em = $this->getEntityManager();
        $subject = $this->createSubject();
        $em->flush();
        $class = $em->getClassMetadata($subject::class);
        $id = $class->getIdentifierValues($subject);
        $em->clear();

        return $em->find($class->getName(), $id) ?? throw new \LogicException('The subject is not persisted.');
    }

    protected function getEntityManager(): EntityManagerInterface
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }
}
