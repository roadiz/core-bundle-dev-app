<?php

declare(strict_types=1);

namespace RZ\Roadiz\SolrBundle\Admin;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\SolrBundle\Message\SolrFullReindexMessage;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * `POST /api/admin/solr/reindex`: queues a SolrFullReindexMessage (long-running operation) and answers 202
 * `{status: queued}`; `?dryRun=1` only checks the right, queues nothing and answers 200 `{status: checked}`. Solr is
 * never contacted here: the worker does, and a message failing every retry lands in the failure transport.
 *
 * Registered by RoadizSolrExtension only when RoadizApiBundle is.
 *
 * @implements ProcessorInterface<null, JsonResponse>
 */
final readonly class AdminSolrReindexProcessor implements ProcessorInterface
{
    public const string ROLE = 'ROLE_SUPERADMIN';

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private ActorAuthorizationChecker $authorizationChecker,
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): JsonResponse
    {
        $actor = $this->adminAuthentication->getActor();
        $this->authorizationChecker->denyAccessUnlessGranted($actor, self::ROLE);
        $request = $context['request'] ?? null;
        if ($request instanceof Request && '1' === $request->query->get('dryRun')) {
            return new JsonResponse(['status' => 'checked', 'dryRun' => true, 'queued' => ['solr']]);
        }
        $this->authorizationChecker->denyUnlessWritable($actor);
        $username = $this->adminAuthentication->getUser()->getUserIdentifier();
        $this->messageBus->dispatch(new SolrFullReindexMessage($username));
        $this->logger->info('Solr full reindex has been queued.');

        return new JsonResponse(['status' => 'queued', 'dryRun' => false, 'queued' => ['solr']], JsonResponse::HTTP_ACCEPTED);
    }
}
