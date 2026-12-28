<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Console;

use RZ\Roadiz\CoreBundle\User\UserSecurityInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class UsersUnexpireCommand extends UsersSecurityCommand
{
    #[\Override]
    protected function configure(): void
    {
        $this->setName('users:unexpire')
            ->setDescription('Remove a user account expiration date');
        parent::configure();
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->changeSecurity(
            $input,
            $output,
            fn (UserSecurityInput $security) => $security->expiresAt = null,
            'Do you really want to remove user “%s” expiration date?',
            'User “%s” unexpired.',
            'User “%s” was not updated.',
        );
    }
}
