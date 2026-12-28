<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Console;

use RZ\Roadiz\CoreBundle\User\UserSecurityInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class UsersEnableCommand extends UsersSecurityCommand
{
    #[\Override]
    protected function configure(): void
    {
        $this->setName('users:enable')
            ->setDescription('Enable a user');
        parent::configure();
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->changeSecurity(
            $input,
            $output,
            fn (UserSecurityInput $security) => $security->enabled = true,
            'Do you really want to enable user “%s”?',
            'User “%s” was enabled.',
            'User “%s” was not enabled.',
        );
    }
}
