<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use RZ\Roadiz\ApiBundle\Admin\Resource\AdminWebhook;
use RZ\Roadiz\ApiBundle\Repository\AdminWebhookRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Entity\Webhook;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\WebhookVoter;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * `GET /api/admin/webhooks[/{id}]`: webhooks; the item is null (404) unless WebhookVoter::READ is granted. The root
 * node id is only exposed when the node is readable (NodeVoter::READ). Filters: `search`, `order[…]`.
 *
 * @implements AdminFilteredCollectionProviderInterface<AdminWebhook>
 *
 * @internal
 */
final readonly class WebhookProvider implements AdminFilteredCollectionProviderInterface
{
    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AuthorizationCheckerInterface $authorizationChecker,
        private AdminWebhookRepository $webhookRepository,
        private AdminListingCollection $collection,
    ) {
    }

    /**
     * @return TraversablePaginator<AdminWebhook>|AdminWebhook|null
     */
    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator|AdminWebhook|null
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $this->adminAuthentication->getUser();

        if (!$operation instanceof CollectionOperationInterface) {
            $id = $uriVariables['id'] ?? null;
            $webhook = \is_string($id) && Uuid::isValid($id) ? $this->webhookRepository->find(Uuid::fromString($id)) : null;

            return $webhook instanceof Webhook && $this->authorizationChecker->isGranted(WebhookVoter::READ, $webhook)
                ? $this->toResource($webhook)
                : null;
        }

        return $this->collection->provide($operation, $context, function (object|array $webhook): AdminWebhook {
            \assert($webhook instanceof Webhook);

            return $this->toResource($webhook);
        });
    }

    public function toResource(Webhook $webhook): AdminWebhook
    {
        $rootNode = $webhook->getRootNode();

        return AdminWebhook::fromEntity($webhook, null !== $rootNode && $this->authorizationChecker->isGranted(NodeVoter::READ, $rootNode));
    }
}
