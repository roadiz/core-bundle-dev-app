<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Message\Handler;

use RZ\Roadiz\CoreBundle\Cache\ReverseProxyCacheLocator;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Message\CachePurgeHttpRequestMessage;
use RZ\Roadiz\CoreBundle\Message\PurgeReverseProxyCacheMessage;
use RZ\Roadiz\CoreBundle\Node\SharedBlockResolver;
use RZ\Roadiz\CoreBundle\Repository\AllStatusesNodesSourcesRepository;
use Symfony\Cmf\Component\Routing\RouteObjectInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\NoHandlerForMessageException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Purges the page of the node-source (itself, or its closest reachable ancestor), then the pages showing it through
 * the placements of a shared block, once each. When it is shown by more than $maxPlacements placements, the whole
 * cache is cleared with one BAN request instead.
 */
#[AsMessageHandler]
final readonly class PurgeReverseProxyCacheMessageHandler
{
    public function __construct(
        private MessageBusInterface $bus,
        private UrlGeneratorInterface $urlGenerator,
        private ReverseProxyCacheLocator $reverseProxyCacheLocator,
        private AllStatusesNodesSourcesRepository $allStatusesNodesSourcesRepository,
        private ?SharedBlockResolver $sharedBlockResolver = null,
        private int $maxPlacements = SharedBlockResolver::MAX_PLACEMENTS,
    ) {
    }

    public function __invoke(PurgeReverseProxyCacheMessage $message): void
    {
        $nodeSource = $this->allStatusesNodesSourcesRepository->find($message->getNodeSourceId());
        if (null === $nodeSource) {
            throw new UnrecoverableMessageHandlingException('NodesSources does not exist anymore.');
        }

        $sharedPages = null !== $this->sharedBlockResolver
            ? $this->sharedBlockResolver->findPagesShowing((int) $nodeSource->getNode()->getId(), $nodeSource->getTranslation(), $this->maxPlacements)
            : [];
        if (null === $sharedPages) {
            $this->sendRequests('BAN', '');

            return;
        }

        $paths = [];
        foreach ([$nodeSource->getFirstReachableParent(), ...$sharedPages] as $page) {
            if (null !== $page) {
                $paths[$this->generatePath($page)] = true;
            }
        }
        foreach (array_keys($paths) as $path) {
            $this->sendRequests(Request::METHOD_PURGE, (string) $path);
        }
    }

    private function generatePath(NodesSources $page): string
    {
        return $this->urlGenerator->generate(
            RouteObjectInterface::OBJECT_BASED_ROUTE_NAME,
            [
                RouteObjectInterface::ROUTE_OBJECT => $page,
            ]
        );
    }

    private function sendRequests(string $method, string $path): void
    {
        foreach ($this->createPurgeRequests($method, $path) as $request) {
            $this->sendRequest($request);
        }
    }

    /**
     * @return CachePurgeHttpRequestMessage[]
     */
    private function createPurgeRequests(string $method, string $path): array
    {
        $requests = [];
        foreach ($this->reverseProxyCacheLocator->getFrontends() as $frontend) {
            $host = $frontend->getHost();
            str_starts_with($host, 'http') || $host = 'http://'.$host;
            $requests[$frontend->getName()] = new CachePurgeHttpRequestMessage(
                $method,
                $host.$path,
                [
                    'timeout' => 3,
                    'headers' => [
                        'Host' => $frontend->getDomainName(),
                    ],
                ]
            );
        }

        return $requests;
    }

    private function sendRequest(CachePurgeHttpRequestMessage $requestMessage): void
    {
        try {
            $this->bus->dispatch(new Envelope($requestMessage));
        } catch (NoHandlerForMessageException $exception) {
            throw new UnrecoverableMessageHandlingException($exception->getMessage(), 0, $exception);
        }
    }
}
