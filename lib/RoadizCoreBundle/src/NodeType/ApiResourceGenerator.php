<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\NodeType;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use Doctrine\Inflector\InflectorFactory;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\Contracts\NodeType\NodeTypeClassLocatorInterface;
use RZ\Roadiz\Contracts\NodeType\NodeTypeInterface;
use RZ\Roadiz\CoreBundle\Api\Controller\GetWebResponseByPathController;
use RZ\Roadiz\CoreBundle\Api\Dto\Archive;
use RZ\Roadiz\CoreBundle\Api\Model\WebResponseInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\String\UnicodeString;
use Symfony\Component\Yaml\Yaml;

final readonly class ApiResourceGenerator
{
    /**
     * @param class-string<WebResponseInterface> $webResponseClass
     */
    public function __construct(
        private ApiResourceOperationNameGenerator $apiResourceOperationNameGenerator,
        private NodeTypeClassLocatorInterface $nodeTypeClassLocator,
        private string $apiResourcesDir,
        private LoggerInterface $logger,
        private string $webResponseClass,
    ) {
    }

    /**
     * Writes the node-type API resource file if it does not exist yet. An existing file is never
     * overwritten (it may hold project customizations) unless $force is true: when it differs from the
     * generated configuration, a warning is logged and getResourceDiff() tells what would change.
     *
     * @return string|null generated resource file path or null if nothing done
     */
    public function generate(NodeTypeInterface $nodeType, bool $force = false): ?string
    {
        $filesystem = new Filesystem();

        if (!$filesystem->exists($this->apiResourcesDir)) {
            throw new \LogicException($this->apiResourcesDir.' folder does not exist.');
        }

        $resourcePath = $this->getResourcePath($nodeType);
        $webResponseResourcePath = $this->getWebResponseResourcePath();

        if (!$filesystem->exists($webResponseResourcePath)) {
            $filesystem->dumpFile(
                $webResponseResourcePath,
                Yaml::dump([
                    'resources' => [
                        $this->webResponseClass => [
                            'operations' => [],
                        ],
                    ],
                ], 7)
            );
        }
        $this->updateWebResponseResource(
            $webResponseResourcePath,
            $this->addWebResponseResourceOperation($nodeType, $webResponseResourcePath)
        );

        $definition = $this->dumpApiResourceDefinition($nodeType);
        if ($filesystem->exists($resourcePath)) {
            if ($definition === file_get_contents($resourcePath)) {
                return null;
            }
            if (!$force) {
                $this->logger->notice('API resource config file differs from generated configuration and has been kept untouched. Run generate:api-resources to see the diff.', [
                    'nodeType' => $nodeType->getName(),
                    'file' => $resourcePath,
                ]);

                return null;
            }
        }

        $filesystem->dumpFile($resourcePath, $definition);
        $this->logger->info('API resource config file has been generated.', [
            'nodeType' => $nodeType->getName(),
            'file' => $resourcePath,
        ]);
        \clearstatcache(true, $resourcePath);

        return $resourcePath;
    }

    /**
     * @return string|null unified diff between the existing resource file and the generated configuration,
     *                     null if the file does not exist or is identical
     *
     * @phpstan-impure
     */
    public function getResourceDiff(NodeTypeInterface $nodeType): ?string
    {
        $resourcePath = $this->getResourcePath($nodeType);
        if (!\is_file($resourcePath)) {
            return null;
        }
        $existing = (string) file_get_contents($resourcePath);
        $definition = $this->dumpApiResourceDefinition($nodeType);
        if ($existing === $definition) {
            return null;
        }

        return $this->unifiedDiff($existing, $definition, $resourcePath, $resourcePath.' (generated)');
    }

    public function remove(NodeTypeInterface $nodeType): void
    {
        $filesystem = new Filesystem();

        if (!$filesystem->exists($this->apiResourcesDir)) {
            throw new \LogicException($this->apiResourcesDir.' folder does not exist.');
        }

        $resourcePath = $this->getResourcePath($nodeType);
        $webResponseResourcePath = $this->getWebResponseResourcePath();

        if ($filesystem->exists($webResponseResourcePath)) {
            $this->updateWebResponseResource(
                $webResponseResourcePath,
                $this->removeWebResponseResourceOperation($nodeType, $webResponseResourcePath)
            );
        }

        if ($filesystem->exists($resourcePath)) {
            $filesystem->remove($resourcePath);
            $this->logger->info('API resource config file has been removed.', [
                'nodeType' => $nodeType->getName(),
                'file' => $resourcePath,
            ]);
            @\clearstatcache(true, $resourcePath);
        }
    }

    public function getResourcePath(NodeTypeInterface $nodeType): string
    {
        return $this->apiResourcesDir.'/'.(new UnicodeString($nodeType->getName()))
                ->lower()
                ->prepend('ns')
                ->append('.yml')
                ->toString();
    }

    /**
     * Rewrites web_response.yml only when its content changes: Yaml::dump drops
     * any comment or formatting a project added to this file.
     */
    private function updateWebResponseResource(string $webResponseResourcePath, array $webResponseResource): void
    {
        if (Yaml::parseFile($webResponseResourcePath) === $webResponseResource) {
            return;
        }
        (new Filesystem())->dumpFile($webResponseResourcePath, Yaml::dump($webResponseResource, 7));
        $this->logger->info('API WebResponse config file has been updated.', [
            'file' => $webResponseResourcePath,
        ]);
        \clearstatcache(true, $webResponseResourcePath);
    }

    private function getWebResponseResourcePath(): string
    {
        return $this->apiResourcesDir.'/web_response.yml';
    }

    private function getResourceName(string $nodeTypeName): string
    {
        return (new UnicodeString($nodeTypeName))
                ->snake()
                ->lower()
                ->toString();
    }

    private function getResourceUriPrefix(NodeTypeInterface $nodeType): string
    {
        $pluralNodeTypeName = InflectorFactory::create()->build()->pluralize($nodeType->getName());

        return '/'.$this->getResourceName($pluralNodeTypeName);
    }

    private function dumpApiResourceDefinition(NodeTypeInterface $nodeType): string
    {
        return Yaml::dump($this->getApiResourceDefinition($nodeType), 7);
    }

    /**
     * Minimal line-based unified diff (LCS), enough for small YAML files.
     *
     * ponytail: O(n*m) LCS table, fine for resource files of a few hundred lines.
     */
    private function unifiedDiff(string $from, string $to, string $fromLabel, string $toLabel, int $context = 3): string
    {
        $a = explode("\n", $from);
        $b = explode("\n", $to);
        $n = \count($a);
        $m = \count($b);
        $lcs = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; --$i) {
            for ($j = $m - 1; $j >= 0; --$j) {
                $lcs[$i][$j] = $a[$i] === $b[$j] ? $lcs[$i + 1][$j + 1] + 1 : max($lcs[$i + 1][$j], $lcs[$i][$j + 1]);
            }
        }

        /** @var list<array{string, string, int, int}> $ops [operation, line, from index, to index] */
        $ops = [];
        $i = $j = 0;
        while ($i < $n || $j < $m) {
            if ($i < $n && $j < $m && $a[$i] === $b[$j]) {
                $ops[] = [' ', $a[$i], $i++, $j++];
            } elseif ($i < $n && ($j === $m || $lcs[$i + 1][$j] >= $lcs[$i][$j + 1])) {
                $ops[] = ['-', $a[$i], $i++, $j];
            } else {
                $ops[] = ['+', $b[$j], $i, $j++];
            }
        }

        $changed = array_keys(array_filter($ops, fn (array $op): bool => ' ' !== $op[0]));
        $output = '--- '.$fromLabel."\n".'+++ '.$toLabel."\n";
        $count = \count($ops);
        $k = 0;
        while ($k < \count($changed)) {
            $start = max(0, $changed[$k] - $context);
            $end = $changed[$k];
            // Merge changes whose contexts overlap into one hunk
            while ($k < \count($changed) && $changed[$k] - $end <= 2 * $context) {
                $end = $changed[$k++];
            }
            $end = min($count - 1, $end + $context);
            $hunk = \array_slice($ops, $start, $end - $start + 1);
            $fromLength = \count(array_filter($hunk, fn (array $op): bool => '+' !== $op[0]));
            $toLength = \count(array_filter($hunk, fn (array $op): bool => '-' !== $op[0]));
            $output .= \sprintf(
                "@@ -%d,%d +%d,%d @@\n",
                $ops[$start][2] + ($fromLength > 0 ? 1 : 0),
                $fromLength,
                $ops[$start][3] + ($toLength > 0 ? 1 : 0),
                $toLength
            );
            foreach ($hunk as $op) {
                $output .= $op[0].$op[1]."\n";
            }
        }

        return $output;
    }

    private function getApiResourceDefinition(NodeTypeInterface $nodeType): array
    {
        $fqcn = (new UnicodeString($this->nodeTypeClassLocator->getSourceEntityFullQualifiedClassName($nodeType)))
            ->trimStart('\\')
            ->toString();

        return [
            'resources' => [
                $fqcn => [
                    'shortName' => $nodeType->getName(),
                    'types' => [$nodeType->getName()],
                    'operations' => [
                        ...$this->getCollectionOperations($nodeType),
                        ...$this->getItemOperations($nodeType),
                    ],
                ],
            ],
        ];
    }

    private function addWebResponseResourceOperation(NodeTypeInterface $nodeType, string $webResponseResourcePath): array
    {
        $getByPathOperationName = $this->apiResourceOperationNameGenerator->generateGetByPath(
            $this->nodeTypeClassLocator->getSourceEntityFullQualifiedClassName($nodeType)
        );
        $webResponseResource = Yaml::parseFile($webResponseResourcePath);

        if (!\array_key_exists($this->webResponseClass, $webResponseResource['resources'])) {
            $webResponseResource = [
                'resources' => [
                    $this->webResponseClass => [
                        'operations' => [],
                    ],
                ],
            ];
        }

        if (\array_key_exists('operations', $webResponseResource['resources'][$this->webResponseClass])) {
            $operations = $webResponseResource['resources'][$this->webResponseClass]['operations'];
        } else {
            $operations = [];
        }

        if (!$nodeType->isReachable()) {
            // Do not add operation if node-type is not reachable
            return $webResponseResource;
        }
        if (\array_key_exists($getByPathOperationName, $operations)) {
            // Do not add operation if already exists
            return $webResponseResource;
        }

        $groups = $this->getItemOperationSerializationGroups($nodeType);
        $operations[$getByPathOperationName] = [
            'method' => 'GET',
            'class' => Get::class,
            'uriTemplate' => '/web_response_by_path',
            'read' => false,
            'controller' => GetWebResponseByPathController::class,
            'normalizationContext' => [
                'pagination_enabled' => false,
                'enable_max_depth' => true,
                'groups' => [
                    $getByPathOperationName,
                    ...array_values(array_filter(array_unique($groups))),
                    ...[
                        'web_response',
                        'walker',
                        'children',
                    ],
                ],
            ],
            'openapi' => [
                'tags' => ['WebResponse'],
                'summary' => 'Get a '.$nodeType->getName().' by its path wrapped in a WebResponse object',
                'description' => 'Get a '.$nodeType->getName().' by its path wrapped in a WebResponse',
                'parameters' => [
                    [
                        'type' => 'string',
                        'name' => 'path',
                        'in' => 'query',
                        'required' => true,
                        'description' => 'Resource path, or `/` for home page',
                        'schema' => [
                            'type' => 'string',
                        ],
                    ],
                ],
            ],
        ];

        $webResponseResource['resources'][$this->webResponseClass]['operations'] = $operations;

        return $webResponseResource;
    }

    private function removeWebResponseResourceOperation(NodeTypeInterface $nodeType, string $webResponseResourcePath): array
    {
        $getByPathOperationName = $this->apiResourceOperationNameGenerator->generateGetByPath(
            $this->nodeTypeClassLocator->getSourceEntityFullQualifiedClassName($nodeType)
        );
        $webResponseResource = Yaml::parseFile($webResponseResourcePath);

        if (!\array_key_exists($this->webResponseClass, $webResponseResource['resources'])) {
            return $webResponseResource;
        }
        if (\array_key_exists('operations', $webResponseResource['resources'][$this->webResponseClass])) {
            $operations = $webResponseResource['resources'][$this->webResponseClass]['operations'];
        } else {
            return $webResponseResource;
        }
        if (!\array_key_exists($getByPathOperationName, $operations)) {
            // Do not remove operation if it does not exist
            return $webResponseResource;
        }

        unset($operations[$getByPathOperationName]);
        $webResponseResource['resources'][$this->webResponseClass]['operations'] = array_filter($operations);

        return $webResponseResource;
    }

    private function getCollectionOperations(NodeTypeInterface $nodeType): array
    {
        if (!$nodeType->isReachable()) {
            return [];
        }
        $operations = [];
        $groups = [
            'nodes_sources_base',
            'nodes_sources_default',
            'urls',
            'tag_base',
            'translation_base',
            'document_display',
            'document_thumbnails',
            'document_display_sources',
            ...$this->getGroupedFieldsSerializationGroups($nodeType),
        ];

        $collectionOperationName = $this->apiResourceOperationNameGenerator->generate(
            $this->nodeTypeClassLocator->getSourceEntityFullQualifiedClassName($nodeType),
            'get_collection'
        );
        $operations = array_merge(
            $operations,
            [
                $collectionOperationName => [
                    'method' => 'GET',
                    'class' => GetCollection::class,
                    'shortName' => $nodeType->getName(),
                    'normalizationContext' => [
                        'enable_max_depth' => true,
                        'groups' => array_values(array_filter(array_unique($groups))),
                    ],
                ],
            ]
        );
        if ($nodeType->isPublishable()) {
            $archivesOperationName = $this->apiResourceOperationNameGenerator->generate(
                $this->nodeTypeClassLocator->getSourceEntityFullQualifiedClassName($nodeType),
                'archives_collection'
            );
            $operations = array_merge(
                $operations,
                [
                    $archivesOperationName => [
                        'method' => 'GET',
                        'class' => GetCollection::class,
                        'shortName' => $nodeType->getName(),
                        'output' => Archive::class,
                        'uriTemplate' => $this->getResourceUriPrefix($nodeType).'/archives',
                        'extraProperties' => [
                            'archive_enabled' => true,
                        ],
                        'openapi' => [
                            'summary' => sprintf(
                                'Retrieve all %s ressources archives months and years',
                                $nodeType->getName()
                            ),
                        ],
                    ],
                ]
            );
        }

        return $operations;
    }

    private function getItemOperationSerializationGroups(NodeTypeInterface $nodeType): array
    {
        return [
            'nodes_sources',
            'node_listing',
            'urls',
            'tag_base',
            'translation_base',
            'document_display',
            'document_thumbnails',
            'document_display_sources',
            ...$this->getGroupedFieldsSerializationGroups($nodeType),
        ];
    }

    private function getItemOperations(NodeTypeInterface $nodeType): array
    {
        if (!$nodeType->isReachable()) {
            return [];
        }
        $groups = $this->getItemOperationSerializationGroups($nodeType);
        $itemOperationName = $this->apiResourceOperationNameGenerator->generate(
            $this->nodeTypeClassLocator->getSourceEntityFullQualifiedClassName($nodeType),
            'get'
        );

        return [
            $itemOperationName => [
                'method' => 'GET',
                'class' => Get::class,
                'shortName' => $nodeType->getName(),
                'normalizationContext' => [
                    'groups' => array_values(array_filter(array_unique($groups))),
                ],
            ],
        ];
    }

    private function getGroupedFieldsSerializationGroups(NodeTypeInterface $nodeType): array
    {
        $groups = [];
        foreach ($nodeType->getFields() as $field) {
            if (null !== $field->getGroupNameCanonical()) {
                $groups[] = (new UnicodeString($field->getGroupNameCanonical()))
                    ->lower()
                    ->snake()
                    ->prepend('nodes_sources_')
                    ->toString()
                ;
            }
        }

        return $groups;
    }
}
