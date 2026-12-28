<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Console;

use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Translation\TranslationManager;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Deletes a translation with TranslationManager, as the system: the default translation cannot be deleted.
 */
final class TranslationsDeleteCommand extends TranslationsCommand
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
        $this->setName('translations:delete')
            ->setDescription('Delete a translation')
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

        $check = $this->translationManager->checkDelete(Actor::system(), $translation);
        if (!$this->printViolations($io, $check)) {
            return 1;
        }

        $io->note('///////////////////////////////'.PHP_EOL.
            '/////////// WARNING ///////////'.PHP_EOL.
            '///////////////////////////////'.PHP_EOL.
            'This operation cannot be undone.'.PHP_EOL.
            'Deleting a translation, you will automatically delete every translated tags, node-sources, url-aliases and documents.');
        foreach ($check->warnings as $warning) {
            $io->warning($warning);
        }
        $confirmation = new ConfirmationQuestion(
            '<question>Are you sure to delete '.$translation->getName().' ('.$translation->getLocale().') translation?</question>',
            false
        );
        if ($io->askQuestion($confirmation)) {
            $this->translationManager->delete(Actor::system(), $translation);
            $io->success('Translation deleted.');
        }

        return 0;
    }
}
