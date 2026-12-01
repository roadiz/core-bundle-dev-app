<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle;

use Symfony\Component\HttpKernel\Bundle\Bundle;

final class RoadizApiBundle extends Bundle
{
    #[\Override]
    public function getPath(): string
    {
        return \dirname(__DIR__);
    }
}
