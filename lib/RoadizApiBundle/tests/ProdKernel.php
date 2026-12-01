<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests;

use App\Kernel;

/**
 * App kernel in `prod`, with its own cache directory (the dev stack may use var/cache/prod).
 */
final class ProdKernel extends Kernel
{
    private ?string $hostProjectDir = null;

    #[\Override]
    public function getProjectDir(): string
    {
        // Auto-detection would stop at the bundle composer.json.
        return $this->hostProjectDir ??= (new Kernel($this->environment, $this->debug))->getProjectDir();
    }

    #[\Override]
    public function getCacheDir(): string
    {
        return parent::getCacheDir().'_surface_test';
    }
}
