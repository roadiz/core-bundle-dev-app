<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\Doctrine\Set\DoctrineSetList;
use Rector\Php55\Rector\String_\StringClassNameToClassConstantRector;
use Rector\Symfony\Set\SymfonySetList;

return RectorConfig::configure()
    ->withPaths([
        __DIR__.'/src',
        __DIR__.'/lib/DocGenerator/src',
        __DIR__.'/lib/Documents/src',
        __DIR__.'/lib/DtsGenerator/src',
        __DIR__.'/lib/EntityGenerator/src',
        __DIR__.'/lib/Jwt/src',
        __DIR__.'/lib/Markdown/src',
        __DIR__.'/lib/Models/src',
        __DIR__.'/lib/OpenId/src',
        __DIR__.'/lib/Random/src',
        __DIR__.'/lib/RoadizApiBundle/src',
        __DIR__.'/lib/RoadizCoreBundle/src',
        __DIR__.'/lib/RoadizRozierBundle/src',
        __DIR__.'/lib/RoadizTwoFactorBundle/src',
        __DIR__.'/lib/RoadizUserBundle/src',
        __DIR__.'/lib/RoadizSolrBundle/src',
    ])
    // Kept on PHP 8.3 syntax while fixes are backported to 2.7 (PHP 8.3): the 8.4 rewrites wait for develop.
    ->withPhpSets(php83: true)
    ->withSets([
        DoctrineSetList::ANNOTATIONS_TO_ATTRIBUTES,
        SymfonySetList::ANNOTATIONS_TO_ATTRIBUTES,
    ])
    ->withSkip([
        __DIR__.'/lib/Rozier/src/node_modules/',
        // Former class names of RoadizRozierBundle: Core must not reference them as classes.
        StringClassNameToClassConstantRector::class => [__DIR__.'/lib/RoadizCoreBundle/src/Explorer/'],
    ])
;
