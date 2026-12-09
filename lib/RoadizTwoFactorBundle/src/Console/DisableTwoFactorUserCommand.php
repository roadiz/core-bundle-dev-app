<?php

declare(strict_types=1);

namespace RZ\Roadiz\TwoFactorBundle\Console;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\TwoFactorBundle\Security\Provider\TwoFactorUserProviderInterface;
use RZ\Roadiz\TwoFactorBundle\Security\TwoFactorResetter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Resets the two-factor authentication of a user as the system actor: logged, and notified to the user.
 */
#[AsCommand(
    name: 'users:2fa:disable',
    description: 'Disable two-factor authentication for a user.',
)]
final class DisableTwoFactorUserCommand extends UsersCommand
{
    public function __construct(
        private readonly TwoFactorResetter $twoFactorResetter,
        TwoFactorUserProviderInterface $twoFactorUserProvider,
        ManagerRegistry $managerRegistry,
        ?string $name = null,
    ) {
        parent::__construct($twoFactorUserProvider, $managerRegistry, $name);
    }

    #[\Override]
    protected function configure(): void
    {
        $this->addArgument(
            'username',
            InputArgument::REQUIRED,
            'Username'
        );
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $name = $input->getArgument('username');
        $user = $this->getUserForInput($input);

        if (!$this->twoFactorResetter->checkReset(Actor::system(), $user)->isValid()) {
            $io->warning('User “'.$name.'” does not have two-factor authentication enabled.');

            return 1;
        }

        $this->twoFactorResetter->reset(Actor::system(), $user);
        $io->success('Two-factor authentication disabled for user “'.$name.'”.');

        return 0;
    }
}
