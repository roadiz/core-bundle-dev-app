<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Console;

use RZ\Roadiz\CoreBundle\User\UserSecurityInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class UsersLockCommand extends UsersSecurityCommand
{
    #[\Override]
    protected function configure(): void
    {
        $this->setName('users:lock')
            ->setDescription('Lock a user account');
        parent::configure();
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->changeSecurity(
            $input,
            $output,
            fn (UserSecurityInput $security) => $security->locked = true,
            'Do you really want to lock user “%s”?',
            'User “%s” locked.',
            'User “%s” was not locked.',
        );
    }
}
