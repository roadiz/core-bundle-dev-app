<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Console;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\User\UserGroupManager;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Command line utils for managing users from terminal.
 */
/**
 * Adds or removes specific roles of a user with UserGroupManager, as the system: removing the last active superadmin
 * role is refused.
 */
final class UsersRolesCommand extends UsersCommand
{
    public function __construct(
        private readonly UserGroupManager $userGroupManager,
        ManagerRegistry $managerRegistry,
        ?string $name = null,
    ) {
        parent::__construct($managerRegistry, $name);
    }

    #[\Override]
    protected function configure(): void
    {
        $this->setName('users:roles')
            ->setDescription('Manage user roles')
            ->addArgument(
                'username',
                InputArgument::REQUIRED,
                'Username'
            )
            ->addOption(
                'add',
                'a',
                InputOption::VALUE_NONE,
                'Add roles to a user'
            )
            ->addOption(
                'remove',
                'r',
                InputOption::VALUE_NONE,
                'Remove roles from a user'
            );
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $user = $this->getUserForInput($input);
        $status = self::SUCCESS;

        if ($input->getOption('add')) {
            $question = new Question('Enter the role name to add');
            while ('' !== $role = (string) $io->askQuestion($question)) {
                $status = $this->setRoles($io, $user, array_values([...$user->getUserRoles(), $role]), 'Role: '.$role.' added.') ?? $status;
            }
        } elseif ($input->getOption('remove')) {
            do {
                $roles = $user->getUserRoles();
                $question = new Question('Enter the role name to remove');
                $question->setAutocompleterValues($roles);
                $role = (string) $io->askQuestion($question);
                if (\in_array($role, $roles, true)) {
                    $kept = array_values(array_filter($roles, fn (string $r) => $r !== $role));
                    $status = $this->setRoles($io, $user, $kept, 'Role: '.$role.' removed.') ?? $status;
                }
            } while ('' !== $role);
        }

        return $status;
    }

    /**
     * @param list<string> $roles
     *
     * @return int|null FAILURE when refused
     */
    private function setRoles(SymfonyStyle $io, User $user, array $roles, string $done): ?int
    {
        $check = $this->userGroupManager->checkSetUserRoles(Actor::system(), $user, $roles);
        if (!$check->isValid()) {
            foreach ($check->violations as $violation) {
                $io->error((string) $violation->getMessage());
            }

            return self::FAILURE;
        }
        $this->userGroupManager->setUserRoles(Actor::system(), $user, $roles);
        $io->success($done);

        return null;
    }
}
