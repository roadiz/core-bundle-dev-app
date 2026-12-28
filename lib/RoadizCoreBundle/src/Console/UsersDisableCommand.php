<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Console;

use RZ\Roadiz\CoreBundle\User\UserSecurityInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class UsersDisableCommand extends UsersSecurityCommand
{
    #[\Override]
    protected function configure(): void
    {
        $this->setName('users:disable')
            ->setDescription('Disable a user');
        parent::configure();
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->changeSecurity(
            $input,
            $output,
            fn (UserSecurityInput $security) => $security->enabled = false,
            'Do you really want to disable user “%s”?',
            'User “%s” disabled.',
            'User “%s” was not disabled.',
        );
    }
}
