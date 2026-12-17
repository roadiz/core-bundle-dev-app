<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Console;

use RZ\Roadiz\CoreBundle\Realm\RealmNodeInheritance;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'realms:inheritance:rebuild',
    description: 'Write every missing inherited (AUTO) realm node, from ROOT realm nodes and from protected nodes to their blocks; with --prune, remove the ones no longer inherited.',
)]
final class RealmsInheritanceRebuildCommand extends Command
{
    public function __construct(private readonly RealmNodeInheritance $realmNodeInheritance, ?string $name = null)
    {
        parent::__construct($name);
    }

    #[\Override]
    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'List realm nodes to write (and to remove) without changing anything.');
        $this->addOption('prune', null, InputOption::VALUE_NONE, 'Also remove the AUTO realm nodes no longer inherited.');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        $result = $this->realmNodeInheritance->rebuild($dryRun, (bool) $input->getOption('prune'));
        $rows = [
            ...array_map(fn (array $item) => [$item['nodeId'], $item['realmName'], 'missing'], $result['missing']),
            ...array_map(fn (array $item) => [$item['nodeId'], $item['realmName'], 'no longer inherited'], $result['removed']),
        ];

        if ([] === $rows) {
            $io->success('Inherited realm nodes are up to date.');

            return Command::SUCCESS;
        }
        if ($io->isVerbose() || $dryRun) {
            $io->table(['node', 'realm', 'AUTO realm node'], $rows);
        }
        $counts = sprintf(
            '%d inherited realm node(s) %s, %d %s.',
            \count($result['missing']),
            $dryRun ? 'missing' : 'written',
            \count($result['removed']),
            $dryRun ? 'no longer inherited' : 'removed',
        );
        if ($dryRun) {
            $io->warning($counts);
        } else {
            $io->success($counts);
        }

        return Command::SUCCESS;
    }
}
