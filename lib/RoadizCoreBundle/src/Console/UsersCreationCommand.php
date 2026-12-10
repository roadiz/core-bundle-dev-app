<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Console;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\User\UserGroupManager;
use RZ\Roadiz\CoreBundle\User\UserInput;
use RZ\Roadiz\CoreBundle\User\UserManager;
use RZ\Roadiz\Random\PasswordGeneratorInterface;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Creates a user with UserManager and gives its roles with UserGroupManager, in one transaction, as the system, with the
 * given password or a generated one, displayed once.
 */
final class UsersCreationCommand extends UsersCommand
{
    public function __construct(
        private readonly UserManager $userManager,
        private readonly UserGroupManager $userGroupManager,
        private readonly TransactionRunner $transactionRunner,
        private readonly PasswordGeneratorInterface $passwordGenerator,
        ManagerRegistry $managerRegistry,
        ?string $name = null,
    ) {
        parent::__construct($managerRegistry, $name);
    }

    #[\Override]
    protected function configure(): void
    {
        $this->setName('users:create')
            ->setDescription('Create a user. Without <info>--plain-password</info> a random password will be generated and displayed.')
            ->addOption('email', 'm', InputOption::VALUE_REQUIRED, 'Set user email.')
            ->addOption('plain-password', 'p', InputOption::VALUE_REQUIRED, 'Set user password (typing plain password in command-line is insecure).')
            ->addOption('back-end', 'b', InputOption::VALUE_NONE, 'Add ROLE_BACKEND_USER to user.')
            ->addOption('super-admin', 's', InputOption::VALUE_NONE, 'Add ROLE_SUPERADMIN to user.')
            ->addUsage('--email=test@test.com --plain-password=secret --back-end --super-admin test')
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
        $name = $input->getArgument('username');
        if (!\is_string($name) || empty($name)) {
            throw new \InvalidArgumentException('Username argument is required.');
        }
        $plainPassword = $input->getOption('plain-password');
        $generated = !\is_string($plainPassword) || '' === $plainPassword;

        $userInput = new UserInput(
            email: $this->askEmail($input, $io),
            username: $name,
            plainPassword: $generated ? $this->passwordGenerator->generatePassword(16) : $plainPassword,
        );
        $roles = [];
        if ($this->askRole($input, $io, 'back-end', 'Is user a backend user?')) {
            $roles[] = 'ROLE_BACKEND_USER';
        }
        if ($this->askRole($input, $io, 'super-admin', 'Is user a super-admin user?')) {
            $roles[] = 'ROLE_SUPERADMIN';
        }

        $check = $this->userManager->checkCreate(Actor::system(), $userInput);
        if (!$check->isValid()) {
            self::printViolations($io, $check);

            return self::FAILURE;
        }
        $user = $this->transactionRunner->run(function () use ($userInput, $roles): User {
            $user = $this->userManager->create(Actor::system(), $userInput);

            return $this->userGroupManager->setUserRoles(Actor::system(), $user, $roles);
        });

        $io->success(sprintf(
            'User “%s”<%s> created.%s',
            $user->getUsername(),
            $user->getEmail(),
            $generated ? ' Password: '.$userInput->plainPassword : ''
        ));

        return self::SUCCESS;
    }

    private function askEmail(InputInterface $input, SymfonyStyle $io): string
    {
        $email = $input->getOption('email');
        if (\is_string($email) && '' !== $email) {
            return $email;
        }
        if (!$input->isInteractive()) {
            throw new \InvalidArgumentException('Email option is required.');
        }
        do {
            $email = $io->askQuestion(new Question('<question>Email</question>'));
        } while (
            !\is_string($email)
            || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || $this->managerRegistry->getRepository(User::class)->emailExists($email)
        );

        return $email;
    }

    private function askRole(InputInterface $input, SymfonyStyle $io, string $option, string $question): bool
    {
        if (true === $input->getOption($option)) {
            return true;
        }

        return $input->isInteractive() && true === $io->askQuestion(new ConfirmationQuestion('<question>'.$question.'</question>', false));
    }

    private static function printViolations(SymfonyStyle $io, CheckResult $check): void
    {
        foreach ($check->violations as $violation) {
            $io->error(trim($violation->getPropertyPath().': '.$violation->getMessage(), ': '));
        }
    }
}
