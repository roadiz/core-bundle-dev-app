<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Command;

use RZ\Roadiz\ApiBundle\Repository\ApiAuthorizationCodeRepository;
use RZ\Roadiz\ApiBundle\Repository\ApiTokenRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

/**
 * Inactive tokens are kept for a while to investigate an incident; those replaced by a rotation, until their session
 * may no longer last. Authorization codes, valid 60 seconds and deleted by
 * their exchange, are not: the expired ones are those never exchanged.
 *
 * @internal
 */
#[AsCronTask(expression: '30 3 * * *', jitter: 120, arguments: '-n -q')]
#[AsCommand(
    name: 'api:tokens:purge',
    description: 'Deletes personal API tokens expired or revoked for longer than the retention time, and expired authorization codes.',
)]
final class ApiTokensPurgeCommand extends Command
{
    public function __construct(
        private readonly ApiTokenRepository $apiTokenRepository,
        private readonly ApiAuthorizationCodeRepository $authorizationCodeRepository,
        #[Autowire(param: 'roadiz_api.admin.token_retention_days')]
        private readonly int $retentionDays,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $before = new \DateTimeImmutable(\sprintf('-%d days', $this->retentionDays));
        (new SymfonyStyle($input, $output))->success(\sprintf(
            '%d personal API tokens (expired or revoked before %s, or rotated in a finished session) and %d expired authorization codes deleted.',
            $this->apiTokenRepository->deleteInactiveSince($before),
            $before->format('Y-m-d H:i'),
            $this->authorizationCodeRepository->deleteExpired(new \DateTimeImmutable()),
        ));

        return Command::SUCCESS;
    }
}
