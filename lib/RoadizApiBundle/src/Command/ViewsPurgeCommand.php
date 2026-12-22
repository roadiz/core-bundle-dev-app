<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Command;

use RZ\Roadiz\ApiBundle\Repository\ViewRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

/**
 * Deleting a user keeps their shared views without owner, and leaves their personal views ownerless: no voter
 * grants these anymore, this command deletes them.
 *
 * @internal
 */
#[AsCronTask(expression: '30 3 * * *', jitter: 120, arguments: '-n -q')]
#[AsCommand(
    name: 'api:views:purge',
    description: 'Delete the personal views of deleted users.',
)]
final class ViewsPurgeCommand extends Command
{
    public function __construct(
        private readonly ViewRepository $viewRepository,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $count = $this->viewRepository->deleteOwnerlessPersonal();
        (new SymfonyStyle($input, $output))->success(\sprintf('%d personal view(s) of deleted users deleted.', $count));

        return Command::SUCCESS;
    }
}
