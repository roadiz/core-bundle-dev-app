<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Console;

use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\NodeType\ApiResourceGenerator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'generate:api-resources',
    description: 'Generate nodes-sources API Platform resource files in <info>config/api_resources</info>.',
)]
final class GenerateApiResourceCommand extends Command
{
    public function __construct(
        private readonly NodeTypes $nodeTypesBag,
        private readonly ApiResourceGenerator $apiResourceGenerator,
        ?string $name = null,
    ) {
        parent::__construct($name);
    }

    #[\Override]
    protected function configure(): void
    {
        $this->addOption(
            'force',
            'f',
            InputOption::VALUE_NONE,
            'Overwrite existing resource files that differ from the generated configuration (project customizations are lost).'
        );
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $nodeTypes = $this->nodeTypesBag->all();

        if (0 === count($nodeTypes)) {
            $io->error('No available node-types…');

            return 1;
        }

        $force = (bool) $input->getOption('force');
        foreach ($nodeTypes as $nt) {
            $resourcePath = $this->apiResourceGenerator->generate($nt, $force);
            if (null !== $resourcePath) {
                $io->writeln('* API resource <info>'.$resourcePath.'</info> has been generated.');
                continue;
            }
            $diff = $this->apiResourceGenerator->getResourceDiff($nt);
            if (null !== $diff) {
                $io->warning(sprintf(
                    '%s differs from the generated configuration and has been kept untouched. Review the diff below, or use --force to overwrite it.',
                    $this->apiResourceGenerator->getResourcePath($nt)
                ));
                $output->writeln($diff, OutputInterface::OUTPUT_RAW);
            }
        }

        return 0;
    }
}
