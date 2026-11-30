<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Console;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Repository\DocumentRepository;
use RZ\Roadiz\Documents\Events\CachePurgeAssetsRequestEvent;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Cleans up documents created before private derivatives were enforced: public thumbnails and raw
 * copies of private documents become private, unless they are used elsewhere (node-sources, tags,
 * attributes, settings), which are only listed. Public documents linked to custom form answers are
 * only listed too: they expose nothing a private attachment protects, and detaching them would lose
 * the answer's file for good.
 */
#[AsCommand(
    name: 'documents:privatize:derivatives',
    description: 'Make private every unused public derivative (thumbnail, raw copy) of a private document, and list the ones to review.',
)]
final class DocumentPrivateDerivativesCommand extends Command
{
    private const int BATCH_SIZE = 50;

    public function __construct(
        private readonly DocumentRepository $documentRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly EventDispatcherInterface $eventDispatcher,
        ?string $name = null,
    ) {
        parent::__construct($name);
    }

    #[\Override]
    protected function configure(): void
    {
        $this->addOption('dry-run', 'd', InputOption::VALUE_NONE, 'Only list documents that would be changed, do not change them.');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        if ($dryRun) {
            $io->note('Dry run');
        }

        $privateIds = $this->documentRepository->findUnusedPublicDerivativeIdsOfPrivateDocuments();
        $toReview = [
            ...array_map(
                fn (int $id): array => [$id, null, 'public derivative of a private document, used elsewhere: review'],
                $this->documentRepository->findUsedPublicDerivativeIdsOfPrivateDocuments($privateIds),
            ),
            ...array_map(
                fn (array $row): array => [$row['id'], null, \sprintf('public, linked to custom form answer #%s: review', $row['answer'])],
                $this->documentRepository->findPublicCustomFormAnswerDocumentIds($privateIds),
            ),
        ];

        $rows = [];
        foreach (array_chunk($privateIds, self::BATCH_SIZE) as $ids) {
            $documents = $this->documentRepository->findByIdsIncludingRaw($ids);
            foreach ($documents as $document) {
                $rows[] = [$document->getId(), $document->getRelativePath(), 'make private'];
                if (!$dryRun) {
                    // Moves the file to private storage (DocumentLifeCycleSubscriber).
                    $document->setPrivate(true);
                }
            }
            $this->entityManager->flush();
            $this->entityManager->clear();
        }

        if (!$output->isQuiet()) {
            $io->table(['Document', 'Path', 'Action'], [...$rows, ...$toReview]);
        }

        if ($dryRun) {
            $io->warning(\sprintf(
                '%d document(s) would be made private without --dry-run, %d document(s) left public to review.',
                \count($rows),
                \count($toReview),
            ));

            return Command::SUCCESS;
        }

        if (\count($rows) > 0) {
            // Processed images of these documents may still be cached in public assets.
            $this->eventDispatcher->dispatch(new CachePurgeAssetsRequestEvent());
        }
        $io->success(\sprintf(
            '%d document(s) made private, %d document(s) left public to review.',
            \count($rows),
            \count($toReview),
        ));

        return Command::SUCCESS;
    }
}
