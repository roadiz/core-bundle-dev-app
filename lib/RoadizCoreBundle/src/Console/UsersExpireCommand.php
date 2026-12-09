<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Console;

use RZ\Roadiz\CoreBundle\User\UserSecurityInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class UsersExpireCommand extends UsersSecurityCommand
{
    #[\Override]
    protected function configure(): void
    {
        $this->setName('users:expire')
            ->setDescription('Set a user account expiration date');
        parent::configure();
        $this->addArgument(
            'expiry',
            InputArgument::OPTIONAL,
            'Expiration date and time (Y-m-d H:i:s)'
        );
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $expirationDate = new \DateTime($input->getArgument('expiry') ?? 'now');
        $date = $expirationDate->format('c');

        return $this->changeSecurity(
            $input,
            $output,
            fn (UserSecurityInput $security) => $security->expiresAt = $expirationDate,
            'Do you really want to set user “%s” expiration date on '.$date.'?',
            'User “%s” expiration date was set on '.$date.'.',
            'User “%s” was not updated.',
        );
    }
}
