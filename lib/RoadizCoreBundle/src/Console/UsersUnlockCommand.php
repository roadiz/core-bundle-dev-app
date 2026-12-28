<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Console;

use RZ\Roadiz\CoreBundle\User\UserSecurityInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class UsersUnlockCommand extends UsersSecurityCommand
{
    #[\Override]
    protected function configure(): void
    {
        $this->setName('users:unlock')
            ->setDescription('Unlock a user account');
        parent::configure();
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->changeSecurity(
            $input,
            $output,
            fn (UserSecurityInput $security) => $security->locked = false,
            'Do you really want to unlock user “%s”?',
            'User “%s” unlocked.',
            'User “%s” was not unlocked.',
        );
    }
}
