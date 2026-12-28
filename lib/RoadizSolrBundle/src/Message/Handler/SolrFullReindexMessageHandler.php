<?php

declare(strict_types=1);

namespace RZ\Roadiz\SolrBundle\Message\Handler;

use Psr\Log\LoggerInterface;
use RZ\Roadiz\SolrBundle\Message\SolrFullReindexMessage;
use RZ\Roadiz\SolrBundle\SolrFullReindexer;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class SolrFullReindexMessageHandler
{
    public function __construct(
        private SolrFullReindexer $fullReindexer,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * A failure is logged and rethrown: Messenger retries the message, then keeps it in the failure transport. A
     * reindex skipped because another one runs is logged by SolrFullReindexer.
     */
    public function __invoke(SolrFullReindexMessage $message): void
    {
        try {
            if (!$this->fullReindexer->reindex()) {
                return;
            }
        } catch (\Throwable $exception) {
            $this->logger->error('Solr full reindex failed: '.$exception->getMessage(), ['username' => $message->username]);

            throw $exception;
        }
        $this->logger->info('Solr index has been rebuilt.', ['username' => $message->username]);
    }
}
