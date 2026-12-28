<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Console;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\User\UserManager;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Deletes a user with UserManager, as the system: the last active superadmin is kept.
 */
final class UsersDeleteCommand extends UsersCommand
{
    public function __construct(
        private readonly UserManager $userManager,
        ManagerRegistry $managerRegistry,
        ?string $name = null,
    ) {
        parent::__construct($managerRegistry, $name);
    }

    #[\Override]
    protected function configure(): void
    {
        $this->setName('users:delete')
            ->setDescription('Delete a user permanently')
            ->addArgument(
                'username',
                InputArgument::REQUIRED,
                'Username'
            );
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $user = $this->getUserForInput($input);
        $name = $user->getUsername();

        $check = $this->userManager->checkDelete(Actor::system(), $user);
        if (!$check->isValid()) {
            foreach ($check->violations as $violation) {
                $io->error((string) $violation->getMessage());
            }

            return 1;
        }
        $confirmation = new ConfirmationQuestion(
            '<question>Do you really want to delete user “'.$name.'”?</question>',
            false
        );
        if ($input->isInteractive() && !$io->askQuestion($confirmation)) {
            $io->warning('User “'.$name.'” was not deleted.');

            return 1;
        }

        $this->userManager->delete(Actor::system(), $user);
        $io->success('User “'.$name.'” deleted.');

        return 0;
    }
}
