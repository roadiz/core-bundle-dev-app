<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Console;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\User\UserManager;
use RZ\Roadiz\CoreBundle\User\UserSecurityInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Changes the account state of a user with UserManager, as the system: the last active superadmin is still kept.
 */
abstract class UsersSecurityCommand extends UsersCommand
{
    public function __construct(
        protected readonly UserManager $userManager,
        ManagerRegistry $managerRegistry,
        ?string $name = null,
    ) {
        parent::__construct($managerRegistry, $name);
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

    /**
     * @param \Closure(UserSecurityInput): mixed $change   sets the new account state
     * @param string                             $question %s is replaced by the username
     * @param string                             $done     %s is replaced by the username
     * @param string                             $notDone  %s is replaced by the username
     */
    protected function changeSecurity(
        InputInterface $input,
        OutputInterface $output,
        \Closure $change,
        string $question,
        string $done,
        string $notDone,
    ): int {
        $io = new SymfonyStyle($input, $output);
        $user = $this->getUserForInput($input);
        $name = (string) $user->getUsername();
        $security = UserSecurityInput::fromUser($user);
        $change($security);

        $check = $this->userManager->checkUpdateSecurity(Actor::system(), $user, $security);
        if (!$check->isValid()) {
            foreach ($check->violations as $violation) {
                $io->error((string) $violation->getMessage());
            }

            return 1;
        }
        if ($input->isInteractive() && !$io->askQuestion(new ConfirmationQuestion('<question>'.sprintf($question, $name).'</question>', false))) {
            $io->warning(sprintf($notDone, $name));

            return 1;
        }

        $this->userManager->updateSecurity(Actor::system(), $user, $security);
        $io->success(sprintf($done, $name));

        return 0;
    }
}
