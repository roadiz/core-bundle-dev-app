<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Logger;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Logger\DoctrineHandler;
use RZ\Roadiz\Documents\UrlGenerators\DocumentUrlGeneratorInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

final class DoctrineHandlerTest extends TestCase
{
    /**
     * After a failed transaction the entity manager is closed: logging must
     * neither write nor throw, so that the original exception is reported.
     */
    public function testClosedEntityManagerIsNotWritten(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('isOpen')->willReturn(false);
        $entityManager->expects(self::never())->method('persist');
        $entityManager->expects(self::never())->method('flush');
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($entityManager);
        // Projects without a dedicated manager for the logs: the application manager is never reopened.
        $registry->method('getManager')->willReturn($entityManager);
        $registry->method('getManagers')->willReturn(['default' => $entityManager]);

        $handler = new DoctrineHandler(
            $registry,
            new TokenStorage(),
            new RequestStack(),
            $this->createStub(DocumentUrlGeneratorInterface::class),
        );

        self::assertFalse($handler->handle(new LogRecord(new \DateTimeImmutable(), 'app', Level::Info, 'Node updated')));
    }
}
