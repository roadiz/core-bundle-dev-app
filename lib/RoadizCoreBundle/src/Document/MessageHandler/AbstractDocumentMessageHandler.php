<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Document\MessageHandler;

use Doctrine\Persistence\ManagerRegistry;
use League\Flysystem\FilesystemOperator;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\CoreBundle\Document\Message\AbstractDocumentMessage;
use RZ\Roadiz\Documents\Models\DocumentInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Contracts\Service\Attribute\Required;

#[AsMessageHandler]
abstract class AbstractDocumentMessageHandler
{
    /** A document that ended the worker this many times (memory exhausted, killed container…) is given up. */
    private const MAX_CRASHES = 2;
    // Longer than the delay after which transports deliver again the message of a lost worker (1 hour by default).
    private const CRASHES_TTL = 86400;

    private ?CacheItemPoolInterface $crashCache = null;

    public function __construct(
        protected readonly ManagerRegistry $managerRegistry,
        protected readonly LoggerInterface $messengerLogger,
        protected readonly FilesystemOperator $documentsStorage,
    ) {
    }

    /**
     * A setter, for the handlers of projects calling the parent constructor.
     */
    #[Required]
    public function setCrashCache(CacheItemPoolInterface $crashCache): void
    {
        $this->crashCache = $crashCache;
    }

    abstract protected function supports(DocumentInterface $document): bool;

    abstract protected function processMessage(AbstractDocumentMessage $message, DocumentInterface $document): void;

    public function __invoke(AbstractDocumentMessage $message): void
    {
        $document = $this->managerRegistry
            ->getRepository(DocumentInterface::class)
            ->find($message->getDocumentId());

        if ($document instanceof DocumentInterface && $this->supports($document)) {
            // A filesystem error follows the transport retry strategy.
            $this->processAndFlush($message, $document);
        }
    }

    /**
     * A worker that dies while handling a message gets it again when it restarts, forever: the retry strategy only
     * counts exceptions, and no other message is handled meanwhile. Each attempt is recorded before it starts and
     * erased when it ends, even with an exception, so the ones left are crashes.
     *
     * @throws UnrecoverableMessageHandlingException after MAX_CRASHES: the message goes to the failure transport
     */
    protected function processAndFlush(AbstractDocumentMessage $message, DocumentInterface $document): void
    {
        // Another file of the document starts again from zero.
        $key = 'document_message_crashes_'.hash('xxh128', static::class.'|'.$message->getDocumentId().'|'.$document->getMountPath());
        $item = $this->crashCache?->getItem($key);
        $crashes = null !== $item && $item->isHit() ? (int) $item->get() : 0;
        if ($crashes >= self::MAX_CRASHES) {
            // Retrying the failed message by hand gets as many attempts.
            $this->crashCache?->deleteItem($key);
            $error = sprintf('%s given up for document %d: it ended the worker %d times, probably out of memory.', $message::class, $message->getDocumentId(), $crashes);
            $this->messengerLogger->error($error, ['path' => $document->getMountPath()]);
            throw new UnrecoverableMessageHandlingException($error);
        }
        if (null !== $item) {
            $this->crashCache?->save($item->set($crashes + 1)->expiresAfter(self::CRASHES_TTL));
        }
        try {
            $this->processMessage($message, $document);
            $this->managerRegistry->getManager()->flush();
        } finally {
            $this->crashCache?->deleteItem($key);
        }
    }
}
