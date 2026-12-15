<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Console;

use RZ\Roadiz\CoreBundle\Repository\UserRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Lists users whose email is the username of another user (case-insensitive): both match the same login identifier.
 * Read-only: rename one of the accounts to fix it.
 */
#[AsCommand(
    name: 'users:duplicates',
    description: 'List users whose email is the username of another user.',
)]
final class UsersDuplicatesCommand extends Command
{
    public function __construct(
        private readonly UserRepository $userRepository,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $collisions = $this->userRepository->findUsernameEmailCollisions();

        if ([] === $collisions) {
            $io->success('No user email is the username of another user.');

            return Command::SUCCESS;
        }

        $io->table(
            ['User ID', 'Username', 'Email', 'Other user ID', 'Other username'],
            array_map(fn (array $row): array => [
                $row['emailUserId'],
                $row['emailUsername'],
                $row['email'],
                $row['usernameUserId'],
                $row['username'],
            ], $collisions),
        );
        $io->error(sprintf('%d user email(s) are the username of another user.', count($collisions)));

        return Command::FAILURE;
    }
}
