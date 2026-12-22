<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Command;

use RZ\Roadiz\ApiBundle\Repository\InboxEntryRepository;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

/**
 * @internal
 */
#[AsCronTask(expression: '30 3 * * *', jitter: 120, arguments: '-n -q')]
#[AsCommand(
    name: 'inbox:purge',
    description: 'Deletes inbox entries resolved for longer than the retention time, and entries whose source no longer exists.',
)]
final class InboxPurgeCommand extends Command
{
    public function __construct(
        private readonly InboxEntryRepository $inboxEntryRepository,
        private readonly TransactionRunner $transactionRunner,
        #[Autowire(param: 'roadiz_api.inbox.retention_days')]
        private readonly int $retentionDays,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $before = new \DateTimeImmutable(\sprintf('-%d days', $this->retentionDays));
        [$expired, $orphans] = $this->transactionRunner->run(function () use ($before): array {
            $orphans = 0;
            foreach ($this->inboxEntryRepository->findSourceClasses() as $sourceClass) {
                $orphans += $this->inboxEntryRepository->deleteOrphans($sourceClass);
            }

            return [$this->inboxEntryRepository->purgeBefore($before), $orphans];
        });

        (new SymfonyStyle($input, $output))->success(\sprintf(
            '%d inbox entries resolved before %s and %d orphan entries deleted.',
            $expired,
            $before->format('Y-m-d H:i'),
            $orphans,
        ));

        return Command::SUCCESS;
    }
}
