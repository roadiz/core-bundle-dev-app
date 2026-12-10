<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Command;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Message\EvaluateSignalMessage;
use RZ\Roadiz\ApiBundle\Repository\SignalRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

/**
 * Dispatches one EvaluateSignalMessage per due signal, then moves its next evaluation according to its frequency.
 * A signal whose next evaluation could not be saved is dispatched again by the next run (evaluations are idempotent).
 */
#[AsCronTask(expression: '*/5 * * * *', arguments: '-n -q')]
#[AsCommand(
    name: 'api:signals:evaluate',
    description: 'Evaluate the signals that are due.',
)]
final class SignalsEvaluateCommand extends Command
{
    private const int BATCH = 200;

    public function __construct(
        private readonly SignalRepository $signalRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $now = new \DateTimeImmutable();
        // ponytail: one batch per run, the rest waits for the next run (every 5 minutes).
        $signals = $this->signalRepository->findDue($now, self::BATCH);
        // One signal at a time: a failed dispatch leaves it, and the next ones, due for the next run.
        foreach ($signals as $signal) {
            $this->messageBus->dispatch(new EvaluateSignalMessage((int) $signal->getId()));
            $signal->ran($now);
            $this->entityManager->flush();
        }
        (new SymfonyStyle($input, $output))->success(\sprintf('%d signal(s) to evaluate.', \count($signals)));

        return Command::SUCCESS;
    }
}
