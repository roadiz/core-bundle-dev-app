<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Security\Fixtures\Entity;

use Doctrine\ORM\Mapping as ORM;
use Gedmo\Mapping\Annotation as Gedmo;

/**
 * Security meta-test fixture: a Gedmo loggable entity without versions collection, mapped by AdminSurfaceKernel only
 * (metadata only, no table).
 */
#[ORM\Entity, ORM\Table(name: 'api_test_fixture_unversioned_loggable'), Gedmo\Loggable]
class UnversionedLoggable
{
    #[ORM\Id, ORM\Column, ORM\GeneratedValue]
    public ?int $id = null;

    #[ORM\Column, Gedmo\Versioned]
    public string $title = '';
}
