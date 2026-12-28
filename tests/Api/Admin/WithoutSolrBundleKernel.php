<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin;

use App\Kernel;
use RZ\Roadiz\SolrBundle\RoadizSolrBundle;

/**
 * App kernel of the `test` environment without RoadizSolrBundle (the administration surface stays enabled).
 */
final class WithoutSolrBundleKernel extends Kernel
{
    #[\Override]
    public function getCacheDir(): string
    {
        return parent::getCacheDir().'_without_solr';
    }

    #[\Override]
    public function registerBundles(): iterable
    {
        foreach (parent::registerBundles() as $bundle) {
            if (!$bundle instanceof RoadizSolrBundle) {
                yield $bundle;
            }
        }
    }
}
