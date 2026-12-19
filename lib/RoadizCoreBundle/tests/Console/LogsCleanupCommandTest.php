<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Console;

use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Console\LogsCleanupCommand;

final class LogsCleanupCommandTest extends TestCase
{
    public function testDescriptionMatchesDefaultPurgeDuration(): void
    {
        $command = new LogsCleanupCommand($this->createMock(ManagerRegistry::class));

        // Default --since is 3 months.
        $this->assertStringContainsString('older than 3 months', $command->getDescription());
    }
}
