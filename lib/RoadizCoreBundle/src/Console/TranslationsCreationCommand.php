<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Console;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Translation\TranslationInput;
use RZ\Roadiz\CoreBundle\Translation\TranslationManager;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Creates a translation with TranslationManager, as the system.
 */
final class TranslationsCreationCommand extends TranslationsCommand
{
    public function __construct(
        ManagerRegistry $managerRegistry,
        private readonly TranslationManager $translationManager,
        ?string $name = null,
    ) {
        parent::__construct($managerRegistry, $name);
    }

    #[\Override]
    protected function configure(): void
    {
        $this->setName('translations:create')
            ->setDescription('Create a translation')
            ->addArgument(
                'name',
                InputArgument::REQUIRED,
                'Translation name'
            )
            ->addArgument(
                'locale',
                InputArgument::REQUIRED,
                'Translation locale'
            );
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $name = (string) $input->getArgument('name');
        $locale = (string) $input->getArgument('locale');
        $translationInput = new TranslationInput($name, $locale);

        if (!$this->printViolations($io, $this->translationManager->checkCreate(Actor::system(), $translationInput))) {
            return 1;
        }

        $confirmation = new ConfirmationQuestion(
            '<question>Are you sure to create '.$name.' ('.$locale.') translation?</question>',
            false
        );
        if ($io->askQuestion($confirmation)) {
            $translation = $this->translationManager->create(Actor::system(), $translationInput);
            $io->success('New '.$translation->getName().' translation for '.$translation->getLocale().' locale.');
        }

        return 0;
    }
}
