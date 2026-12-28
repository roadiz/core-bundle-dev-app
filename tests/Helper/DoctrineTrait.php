<?php

declare(strict_types=1);

namespace App\Tests\Helper;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Entity manager and connection of the current kernel: read again at each call, as a client may reboot it.
 */
trait DoctrineTrait
{
    protected static function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    protected static function connection(): Connection
    {
        return static::em()->getConnection();
    }
}
