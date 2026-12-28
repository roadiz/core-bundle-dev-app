<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Command;

use RZ\Roadiz\ApiBundle\Token\ApiTokenIssuer;
use RZ\Roadiz\ApiBundle\Token\ApiTokenOrigin;
use RZ\Roadiz\CoreBundle\Repository\UserRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * @internal
 */
#[AsCommand(
    name: 'api:token:create',
    description: 'Issue a personal API token for a back-office user (service accounts, CI). The secret is shown once.',
)]
final class CreateApiTokenCommand extends Command
{
    public function __construct(
        private readonly ApiTokenIssuer $issuer,
        private readonly UserRepository $userRepository,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('username', InputArgument::REQUIRED, 'Username of the token owner')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Token name (required), e.g. the machine or the CI job using it')
            ->addOption('expires', null, InputOption::VALUE_REQUIRED, 'Lifetime in days (default: roadiz_api.admin.token_default_lifetime)')
            ->addOption('read-only', null, InputOption::VALUE_NONE, 'Refuse every write with this token')
            ->addOption('no-admin', null, InputOption::VALUE_NONE, 'Never grant the administration roles (roadiz_api.admin.administration_roles) to this token');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $username = (string) $input->getArgument('username');
        $name = (string) $input->getOption('name');
        if ('' === trim($name)) {
            $io->error('--name is required: name the token after the machine or the CI job using it.');

            return Command::INVALID;
        }
        $expires = $input->getOption('expires');
        if (null !== $expires && !ctype_digit((string) $expires)) {
            $io->error('--expires must be a number of days.');

            return Command::INVALID;
        }

        $user = $this->userRepository->findOneBy(['username' => $username]);
        if (null === $user) {
            $io->error(\sprintf('User "%s" does not exist.', $username));

            return Command::FAILURE;
        }

        try {
            ['token' => $token, 'secret' => $secret] = $this->issuer->issue(
                $user,
                $name,
                ApiTokenOrigin::CONSOLE,
                (bool) $input->getOption('read-only'),
                null !== $expires ? (int) $expires : null,
                administration: !$input->getOption('no-admin'),
            );
        } catch (\InvalidArgumentException|AuthenticationException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        $io->success(\sprintf(
            'Token "%s" issued for %s, %s%s, expires on %s. Copy it now, it will not be shown again:',
            $token->getName(),
            $username,
            $token->isReadOnly() ? 'read-only' : 'read-write',
            $token->hasAdministration() ? '' : ', without administration',
            $token->getExpiresAt()->format(\DATE_ATOM),
        ));
        // Secret on its own line, never logged.
        $output->writeln($secret, OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }
}
