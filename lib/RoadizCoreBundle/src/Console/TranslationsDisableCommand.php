<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Console;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Translation\TranslationInput;
use RZ\Roadiz\CoreBundle\Translation\TranslationManager;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Disables a translation with TranslationManager, as the system: the default translation cannot be disabled.
 */
final class TranslationsDisableCommand extends TranslationsCommand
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
        $this->setName('translations:disable')
            ->setDescription('Disables a translation')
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
        $locale = $input->getArgument('locale');

        $translation = $this->managerRegistry
            ->getRepository(Translation::class)
            ->findOneByLocale($locale);

        if (null === $translation) {
            $io->error('Translation for locale '.$locale.' does not exist.');

            return 1;
        }

        $translationInput = TranslationInput::fromTranslation($translation);
        $translationInput->available = false;
        if (!$this->printViolations($io, $this->translationManager->checkUpdate(Actor::system(), $translation, $translationInput))) {
            return 1;
        }

        $confirmation = new ConfirmationQuestion(
            '<question>Are you sure to disable '.$translation->getName().' ('.$translation->getLocale().') translation?</question>',
            false
        );
        if ($io->askQuestion($confirmation)) {
            $this->translationManager->update(Actor::system(), $translation, $translationInput);
            $io->success('Translation disabled.');
        }

        return 0;
    }
}
