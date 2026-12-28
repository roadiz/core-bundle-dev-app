<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Console;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Node\TrashManager;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodeRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

#[AsCronTask(expression: '0 3 1 * *', jitter: 120, arguments: '-n -q')]
#[AsCommand(
    name: 'nodes:empty-trash',
    description: 'Remove definitely deleted nodes.',
)]
final class NodesEmptyTrashCommand extends Command
{
    private const int BATCH_SIZE = 100;

    public function __construct(
        private readonly ManagerRegistry $managerRegistry,
        private readonly TrashManager $trashManager,
        private readonly AllStatusesNodeRepository $allStatusesNodeRepository,
        ?string $name = null,
    ) {
        parent::__construct($name);
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $emptiedCount = $this->allStatusesNodeRepository->countDeleted();
        if (0 === $emptiedCount) {
            $io->success('Nodes trashcan is already empty.');

            return 0;
        }

        $confirmation = new ConfirmationQuestion(
            sprintf('<question>Are you sure to empty nodes trashcan, %d nodes will be lost forever?</question> [y/N]: ', $emptiedCount),
            false
        );

        if ($input->isInteractive() && !$io->askQuestion($confirmation)) {
            return 0;
        }

        $actor = Actor::system();
        $io->progressStart();
        // One transaction per batch of deleted root nodes, children included.
        while (0 < $removed = $this->trashManager->emptyTrash($actor, self::BATCH_SIZE)) {
            $this->managerRegistry->getManager()->clear();
            $io->progressAdvance($removed);
        }
        $io->progressFinish();
        foreach ($this->trashManager->check($actor)->warnings as $warning) {
            $io->warning($warning);
        }
        $io->success('Nodes trashcan has been emptied.');

        return 0;
    }
}
