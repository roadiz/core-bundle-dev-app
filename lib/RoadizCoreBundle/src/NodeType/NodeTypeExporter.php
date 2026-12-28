<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\NodeType;

use RZ\Roadiz\Contracts\NodeType\NodeTypeClassLocatorInterface;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\Documentation\Generators\DocumentationGenerator;
use RZ\Roadiz\Typescript\Declaration\DeclarationGeneratorFactory;
use RZ\Roadiz\Typescript\Declaration\Generators\DeclarationGenerator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Exports the decorated node-types as a Markdown documentation archive or as TypeScript declarations. The caller
 * checks ROLE_ACCESS_NODETYPES.
 */
final readonly class NodeTypeExporter
{
    public function __construct(
        private DecoratedNodeTypes $nodeTypesBag,
        private TranslatorInterface $translator,
        private NodeTypeClassLocatorInterface $nodeTypeClassLocator,
    ) {
    }

    /**
     * Writes a zip archive of the Markdown documentation (one page per node-type and a `_sidebar.md`).
     *
     * @return string path of a temporary file, the caller deletes it
     */
    public function exportDocumentation(): string
    {
        $generator = new DocumentationGenerator($this->nodeTypesBag, $this->translator);
        $filesystem = new Filesystem();
        $path = $filesystem->tempnam(sys_get_temp_dir(), 'rz_node_types_');
        try {
            $zip = new \ZipArchive();
            if (true !== $zip->open($path, \ZipArchive::OVERWRITE)) {
                throw new \RuntimeException('Unable to create the archive.');
            }
            $zip->addFromString('_sidebar.md', $generator->getNavBar());
            foreach ([...$generator->getReachableTypeGenerators(), ...$generator->getNonReachableTypeGenerators()] as $typeGenerator) {
                $zip->addFromString($typeGenerator->getPath(), $typeGenerator->getContents());
            }
            if (!$zip->close()) {
                throw new \RuntimeException('Unable to write the archive.');
            }
        } catch (\Throwable $exception) {
            $filesystem->remove($path);
            throw $exception;
        }

        return $path;
    }

    public function exportTypescriptDeclarations(): string
    {
        $generator = new DeclarationGenerator(
            new DeclarationGeneratorFactory($this->nodeTypesBag, $this->nodeTypeClassLocator),
            $this->nodeTypeClassLocator
        );

        return $generator->getContents();
    }
}
