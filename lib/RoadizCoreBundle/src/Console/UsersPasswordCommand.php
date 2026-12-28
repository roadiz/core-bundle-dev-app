<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Console;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\User\UserInput;
use RZ\Roadiz\CoreBundle\User\UserManager;
use RZ\Roadiz\Random\PasswordGeneratorInterface;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Sets a user password with UserManager, as the system, and displays it once.
 */
final class UsersPasswordCommand extends UsersCommand
{
    public function __construct(
        private readonly PasswordGeneratorInterface $passwordGenerator,
        private readonly UserManager $userManager,
        ManagerRegistry $managerRegistry,
        ?string $name = null,
    ) {
        parent::__construct($managerRegistry, $name);
    }

    #[\Override]
    protected function configure(): void
    {
        $this->setName('users:password')
            ->setDescription('Regenerate a new password for user')
            ->addArgument(
                'username',
                InputArgument::REQUIRED,
                'Username'
            )->addOption(
                'length',
                'l',
                InputOption::VALUE_OPTIONAL,
                default: 16,
            )
            ->addOption(
                'plain-password',
                'p',
                InputOption::VALUE_REQUIRED,
                'Set user password (typing plain password in command-line is insecure).'
            );
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $user = $this->getUserForInput($input);
        $name = $user->getUsername();
        $plainPassword = $input->getOption('plain-password');
        $password = \is_string($plainPassword) && '' !== $plainPassword
            ? $plainPassword
            : $this->passwordGenerator->generatePassword((int) $input->getOption('length'));

        $userInput = UserInput::fromUser($user);
        $userInput->plainPassword = $password;
        $check = $this->userManager->checkUpdate(Actor::system(), $user, $userInput);
        if (!$check->isValid()) {
            foreach ($check->violations as $violation) {
                $io->error((string) $violation->getMessage());
            }

            return 1;
        }
        $confirmation = new ConfirmationQuestion(
            '<question>Do you really want to regenerate user “'.$name.'” password?</question>',
            false
        );
        if ($input->isInteractive() && !$io->askQuestion($confirmation)) {
            $io->warning('User password was not changed.');

            return 1;
        }

        $this->userManager->update(Actor::system(), $user, $userInput);
        $io->success('A new password was regenerated for '.$name.': '.$password);

        return 0;
    }
}
